<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Installation;

use App\Audit\AuditLog;
use App\Audit\ChainKeys;
use App\Backup\Backups;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Query\Builder;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A new key of the application (S-1881). The old one stays among the earlier keys: with it every value can be
 * read until it is written anew, and what was sealed before is still checked with it.
 */
class KeyChange
{
    /** How every value of the encrypter begins: {"iv":. */
    private const string BEGINS = 'eyJpdiI6';

    private const int STEP = 200;

    public function __construct(private readonly Application $app, private readonly Installation $installation, private readonly Backups $backups) {}

    /** Whether a run that made a new key did not come to its end. */
    public function unfinished(): bool
    {
        return is_file($this->mark()) && trim((string) file_get_contents($this->mark())) !== self::nameOf(config()->string('app.key'));
    }

    /** Puts a new key into .env and uses it from now on. False: .env is as it was. */
    public function begin(): bool
    {
        $old = config()->string('app.key');
        $new = 'base64:'.base64_encode(Encrypter::generateKey(config()->string('app.cipher')));
        $earlier = array_values(array_unique([$old, ...array_filter(config()->array('app.previous_keys'), is_string(...))]));
        // Before the key: a run that ends between the two goes on instead of making one more key.
        if (@file_put_contents($this->mark(), self::nameOf($old)) === false) {
            return false;
        }
        // A cached configuration holds the old key: without it, .env counts at once.
        $cached = $this->app->configurationIsCached();
        if ($cached) {
            Artisan::call('config:clear');
        }
        $written = $this->installation->changeKey($new, $earlier);
        if ($cached) {
            Artisan::call('config:cache');
        }
        if (! $written) {
            @unlink($this->mark());

            return false;
        }
        config(['app.key' => $new, 'app.previous_keys' => $earlier]);
        foreach (['encrypter', ChainKeys::class, AuditLog::class] as $known) {
            $this->app->forgetInstance($known);
        }
        Crypt::clearResolvedInstance('encrypter');
        // Workers that run on know only the old key.
        Artisan::call('queue:restart');

        return true;
    }

    public function finish(): void
    {
        @unlink($this->mark());
    }

    /** @return list<string> what the modules have to say after making their hashes anew */
    public function hashAnew(): array
    {
        $said = [];
        foreach ($this->app->tagged(HashedByKey::TAG) as $module) {
            /** @var HashedByKey $module */
            $said[] = $module->hashAnew();
        }

        return array_values(array_filter($said, is_string(...)));
    }

    /**
     * Every encrypted value of every table, whoever wrote it: a new field of a module needs no word here.
     * A value the current key opens stays, so a second run goes on where the first one ended.
     *
     * @return array{written: int, unreadable: array<string, int>} the second by table
     */
    public function writeAnew(): array
    {
        $written = 0;
        $unreadable = [];
        foreach ($this->backups->tables() as $table) {
            $columns = $this->columns($table);
            $id = $this->idOf($table);
            if ($columns === [] || $id === null) {
                continue;
            }
            $last = null;
            do {
                $rows = $this->encrypted($table, $columns)->when($last !== null, fn (Builder $q) => $q->where($id, '>', $last))
                    ->orderBy($id)->limit(self::STEP)->get([$id, ...$columns]);
                foreach ($rows as $row) {
                    $values = (array) $row;
                    $last = $values[$id];
                    foreach ($columns as $column) {
                        $result = $this->anew($values[$column]);
                        if ($result === false) {
                            $unreadable[$table] = ($unreadable[$table] ?? 0) + 1;
                        } elseif ($result !== null) {
                            $written += $this->replace($table, $id, $last, $column);
                        }
                    }
                }
            } while ($rows->count() === self::STEP);
        }

        return ['written' => $written, 'unreadable' => $unreadable];
    }

    /** @return list<string> the columns that are looked through */
    public function columns(string $table): array
    {
        return array_values(array_map(fn (array $c): string => $c['name'], array_filter(Schema::getColumns($table), fn (array $c): bool => preg_match('/text|json|varchar/i', $c['type_name']) === 1)));
    }

    /** The one column that names a row; tables that only link two others have none, and nothing to encrypt. */
    public function idOf(string $table): ?string
    {
        foreach (Schema::getIndexes($table) as $index) {
            if ($index['primary'] && count($index['columns']) === 1) {
                return $index['columns'][0];
            }
        }

        return null;
    }

    /** Everybody signs in again: sessions, "remember me", known devices, and links for a new or first password. Returns the open invitations that ended. */
    public function signEverybodyOut(): int
    {
        return DB::transaction(function (): int {
            DB::table('users')->update(['session_version' => DB::raw('session_version + 1'), 'remember_token' => null]);
            if (config('session.driver') === 'database') {
                DB::connection(is_string($name = config('session.connection')) ? $name : null)->table(config()->string('session.table'))->delete();
            }
            DB::table('password_reset_tokens')->delete();

            return DB::table('invitation_tokens')->delete();
        });
    }

    /** Jobs that failed and are kept for another try, with texts and recipients only an earlier key opens. */
    public function failedJobs(): int
    {
        $name = config('queue.failed.database');
        $table = config('queue.failed.table');
        $kept = DB::connection(is_string($name) ? $name : null);
        if (! is_string($table) || ! $kept->getSchemaBuilder()->hasTable($table)) {
            return 0;
        }
        $count = 0;
        foreach ($kept->table($table)->where('payload', 'like', '%'.self::BEGINS.'%')->orderBy('id')->lazy(self::STEP) as $job) {
            $payload = json_decode(is_string($job->payload ?? null) ? $job->payload : '', true);
            $count += $this->anew(is_array($payload) && is_array($payload['data'] ?? null) ? ($payload['data']['command'] ?? null) : null) === null ? 0 : 1;
        }

        return $count;
    }

    /** @param  list<string>  $columns */
    private function encrypted(string $table, array $columns): Builder
    {
        return DB::table($table)->where(function (Builder $q) use ($columns): void {
            foreach ($columns as $column) {
                // A setting is JSON: its text stands in quotes. "like" reads JSON as text in every database.
                $q->orWhere($column, 'like', self::BEGINS.'%')->orWhere($column, 'like', '"'.self::BEGINS.'%');
            }
        });
    }

    /** The value under the current key; null when there is nothing to do, false when no key opens it. */
    private function anew(#[\SensitiveParameter] mixed $stored): string|false|null
    {
        $json = is_string($stored) && str_starts_with($stored, '"');
        $value = $json ? json_decode($stored, true) : $stored;
        if (! is_string($value) || ! str_starts_with($value, self::BEGINS)) {
            return null;
        }
        $current = new Encrypter(Crypt::getKey(), config()->string('app.cipher'));
        try {
            $current->decryptString($value);

            return null;
        } catch (DecryptException) {
        }
        try {
            $value = $current->encryptString(Crypt::decryptString($value));
        } catch (DecryptException) {
            return false;
        }

        return $json ? json_encode($value, JSON_THROW_ON_ERROR) : $value;
    }

    /** One row at a time, read again under a lock: what somebody saved in between is never written over. */
    private function replace(string $table, string $id, mixed $key, string $column): int
    {
        return DB::transaction(function () use ($table, $id, $key, $column): int {
            $new = $this->anew(DB::table($table)->where($id, $key)->lockForUpdate()->value($column));

            return is_string($new) ? DB::table($table)->where($id, $key)->update([$column => $new]) : 0;
        }, 3);
    }

    private function mark(): string
    {
        return storage_path('app/key-change');
    }

    /** Tells one key from another without holding it. */
    private static function nameOf(#[\SensitiveParameter] string $key): string
    {
        return substr(hash('sha256', 'projektrack.key-change|'.$key), 0, 16);
    }
}
