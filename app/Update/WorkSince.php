<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Update;

use Closure;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Throwable;

/**
 * What people did since an update that must not be lost without a word when it
 * is taken back (S-1878): read before the tables are dropped, kept beside the
 * snapshot in case going back is ended in the middle, and used afterwards.
 *
 * @phpstan-type Since array{people: array<string, array{tenant: string, closed: string|null, password: string|null, version: int}>, numbers: array<string, array<string, list<string>>>, audit: array<string, array{seq: int, hash: string, kept?: int}>, unread: list<string>}
 */
final class WorkSince
{
    /** Tag of lists of tables with "tenant_id" and "number" of documents that go to others; each module names its own. */
    public const string NUMBERED = 'update.numbered';

    /**
     * Read once: a second try finds tables that are half put back.
     *
     * @param  Closure(string): iterable<array<array-key, mixed>>  $before  the rows of a table in the snapshot
     * @return Since
     */
    public function read(string $file, Closure $before): array
    {
        $since = self::kept($file);
        if ($since === null) {
            $unread = [];
            $numbers = [];
            foreach (app()->tagged(self::NUMBERED) as $tables) {
                foreach (is_array($tables) ? array_filter($tables, is_string(...)) : [] as $table) {
                    foreach ($this->attempt($table, fn (): array => $this->numbers($table, $before), $unread) as $tenant => $given) {
                        $numbers[$tenant][$table] = $given;
                    }
                }
            }
            $people = $this->attempt('users', fn (): array => $this->people($before), $unread);
            $audit = $this->attempt('audit_log', fn (): array => $this->lastEntries(), $unread);
            $since = ['people' => $people, 'numbers' => $numbers, 'audit' => $audit, 'unread' => $unread];
            $this->keep($file, $since);
        }

        return $since;
    }

    /** @return Since|null */
    public static function kept(string $file): ?array
    {
        if (! is_file($file)) {
            return null;
        }

        /** @var Since */
        return json_decode(Crypt::decryptString((string) file_get_contents($file)), true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * Who was shut out since stays shut out, and a password that was changed since stays changed: the old one
     * may be in the wrong hands. Its owner chooses a new one after signing in.
     *
     * @param  Since  $since
     */
    public function keepOut(string $file, array $since): void
    {
        foreach ($since['people'] as $id => $person) {
            DB::table('users')->where('id', $id)->update([
                ...($person['closed'] === null ? [] : ['deactivated_at' => $person['closed']]),
                ...($person['password'] === null ? [] : ['password' => $person['password'], 'session_version' => $person['version'], 'must_change_password' => true]),
            ]);
        }
        // Before anybody works again: where the log of each company ends now.
        foreach (array_keys($since['audit']) as $tenant) {
            $since['audit'][$tenant]['kept'] = (int) self::text(DB::table('audit_log')->where('tenant_id', $tenant)->max('seq'));
        }
        $this->keep($file, $since);
    }

    /**
     * @template T
     *
     * @param  Closure(): array<string, T>  $read
     * @param  list<string>  $unread
     * @return array<string, T>
     */
    private function attempt(string $table, Closure $read, array &$unread): array
    {
        try {
            return $read();
        } catch (Throwable) {
            // The new version may have changed the table, or it is gone.
            $unread[] = $table;

            return [];
        }
    }

    /** @param Since $since */
    private function keep(string $file, array $since): void
    {
        // It holds hashes of passwords, for the time the way back takes.
        File::replace($file, Crypt::encryptString(json_encode($since, JSON_THROW_ON_ERROR)), 0600);
    }

    /**
     * Of one company, for its audit log.
     *
     * @param  Since  $since
     * @return array{numbers: array<string, list<string>>, entries_gone: int|null, last_seq: int|null, last_hash: string|null, accounts_closed: int, passwords_changed: int, unread: list<string>}
     */
    public static function of(array $since, string $tenant): array
    {
        $people = array_filter($since['people'], fn (array $p): bool => $p['tenant'] === $tenant);
        $last = $since['audit'][$tenant] ?? null;

        return [
            'numbers' => $since['numbers'][$tenant] ?? [],
            'entries_gone' => $last === null ? null : $last['seq'] - ($last['kept'] ?? 0),
            'last_seq' => $last['seq'] ?? null,
            'last_hash' => $last['hash'] ?? null,
            'accounts_closed' => count(array_filter($people, fn (array $p): bool => $p['closed'] !== null)),
            'passwords_changed' => count(array_filter($people, fn (array $p): bool => $p['password'] !== null)),
            'unread' => $since['unread'],
        ];
    }

    /**
     * @param  Closure(string): iterable<array<array-key, mixed>>  $before
     * @return array<string, array{tenant: string, closed: string|null, password: string|null, version: int}>
     */
    private function people(Closure $before): array
    {
        $now = [];
        foreach (DB::table('users')->select(['id', 'deactivated_at', 'password', 'session_version'])->cursor() as $row) {
            $now[self::text($row->id)] = $row;
        }
        $people = [];
        foreach ($before('users') as $row) {
            $id = self::text($row['id'] ?? null);
            $then = isset($now[$id]) ? $now[$id] : null;
            $closed = match (true) {
                ($row['deactivated_at'] ?? null) !== null => null,
                // Deleted since.
                $then === null => gmdate('Y-m-d H:i:s'),
                default => is_string($then->deactivated_at) ? $then->deactivated_at : null,
            };
            // A better hash of the same password moves no version.
            $changed = $then !== null && $then->password !== ($row['password'] ?? null) && (int) self::text($then->session_version) !== (int) self::text($row['session_version'] ?? null);
            if ($closed !== null || $changed) {
                $people[$id] = ['tenant' => self::text($row['tenant_id'] ?? null), 'closed' => $closed, 'password' => $changed ? self::text($then->password) : null, 'version' => $changed ? (int) self::text($then->session_version) : 0];
            }
        }

        return $people;
    }

    /**
     * @param  Closure(string): iterable<array<array-key, mixed>>  $before
     * @return array<string, list<string>> by company
     */
    private function numbers(string $table, Closure $before): array
    {
        $given = [];
        foreach ($before($table) as $row) {
            $given[self::text($row['tenant_id'] ?? null).'|'.self::text($row['number'] ?? null)] = true;
        }
        $since = [];
        foreach (DB::table($table)->whereNotNull('number')->orderBy('tenant_id')->orderBy('number')->select(['tenant_id', 'number'])->distinct()->get() as $row) {
            if (! isset($given[self::text($row->tenant_id).'|'.self::text($row->number)])) {
                $since[self::text($row->tenant_id)][] = self::text($row->number);
            }
        }

        return $since;
    }

    /** @return array<string, array{seq: int, hash: string}> by company */
    private function lastEntries(): array
    {
        $last = [];
        foreach (DB::table('audit_log')->distinct()->pluck('tenant_id') as $tenant) {
            $entry = DB::table('audit_log')->where('tenant_id', $tenant)->orderByDesc('seq')->first(['seq', 'hash']);
            $last[self::text($tenant)] = ['seq' => (int) self::text($entry?->seq), 'hash' => self::text($entry?->hash)];
        }

        return $last;
    }

    private static function text(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }
}
