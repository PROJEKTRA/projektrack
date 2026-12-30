<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Update;

use App\Audit\AuditAnchor;
use App\Backup\BackupFile;
use App\Backup\Backups;
use App\Backup\QueuedMails;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Pdo\Mysql;
use RuntimeException;
use Throwable;
use ZipArchive;

/**
 * The whole database as it was before an update, for the way back (S-1878).
 * Unlike a backup it holds the tables themselves, so they are made anew
 * whatever the new version did to them, and it belongs to this installation
 * only: encrypted for a key that lies beside it for a day.
 *
 * It takes every table of the database: that has to belong to the program alone.
 */
final class Snapshot
{
    /** Made anew without rows: rebuilt, or the sign-ins that would lie on the disk for a day. */
    private const array EMPTY = ['cache', 'cache_locks', 'sessions'];

    private const string ID = '/\A[0-9A-Za-z-]{1,60}\z/';

    public function __construct(private readonly Backups $backups, private readonly AuditAnchor $anchor, private readonly WorkSince $work) {}

    public static function folder(): string
    {
        return storage_path('snapshots');
    }

    public function file(string $id): string
    {
        return self::folder().'/'.$this->id($id).'.ptkbak';
    }

    public function keyFile(string $id): string
    {
        return self::folder().'/'.$this->id($id).'.key';
    }

    /** What was done since the update, while it is taken back by hand; encrypted. */
    public function sinceFile(string $id): string
    {
        return self::folder().'/'.$this->id($id).'.since';
    }

    /**
     * Written, read back and counted: only then the update goes on.
     *
     * @param  bool  $alone  the pages are closed: whoever still works in the database is waited for, then ended
     * @return array<string, string> what has to be the same afterwards
     */
    public function make(string $id, bool $alone = false): array
    {
        File::ensureDirectoryExists(self::folder(), 0700);
        @chmod(self::folder(), 0700);
        if ($alone && $this->isMysql() && ! $this->endOthers()) {
            throw new RuntimeException('Somebody else still works in the database.');
        }
        $keys = BackupFile::generateKeys();
        $work = $this->backups->workFolder();
        $zip = new ZipArchive;
        try {
            if ($zip->open($work.'/snapshot.zip', ZipArchive::CREATE | ZipArchive::EXCL) !== true) {
                throw new RuntimeException('The snapshot could not be started.');
            }
            $manifest = $this->plain(function () use ($zip, $work): array {
                // One picture of all tables, whatever the server has as default.
                if ($this->isMysql() && DB::transactionLevel() === 0) {
                    DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
                }

                return DB::transaction(function () use ($zip, $work): array {
                    $anchors = $this->anchor->all();
                    $tables = [];
                    foreach ($this->tables() as $table) {
                        $tables[$table] = ['sql' => $this->definition($table), ...$this->read($table, "{$work}/{$table}.jsonl")];
                        $zip->addFile("{$work}/{$table}.jsonl", "tables/{$table}.jsonl");
                    }

                    return ['format' => 1, 'driver' => $this->isMysql() ? 'mysql' : 'sqlite', 'version' => config()->string('app.version'), 'tables' => $tables, 'sequences' => $this->sequences(), 'kept' => $this->kept(), 'anchors' => $anchors];
                });
            });
            $zip->addFromString('manifest.json', json_encode($manifest, JSON_THROW_ON_ERROR));
            if (! $zip->close()) {
                throw new RuntimeException('The snapshot could not be written. Is the disk full?');
            }
            File::replace($this->keyFile($id), $keys['secret'], 0600);
            try {
                BackupFile::encrypt($work.'/snapshot.zip', $this->file($id).'.part', $keys['public']);
                @chmod($this->file($id).'.part', 0600);
                // Before it counts as made: open it with the key that lies there, and count.
                $this->open($id, $work, $this->file($id).'.part', $zip);
                foreach ($manifest['tables'] as $table => $told) {
                    if ($this->count($zip, $table) !== ['rows' => $told['rows'], 'hash' => $told['hash']]) {
                        throw new RuntimeException("The snapshot of {$table} is not complete.");
                    }
                }
                if (! rename($this->file($id).'.part', $this->file($id))) {
                    throw new RuntimeException('The snapshot could not be written.');
                }
            } catch (Throwable $e) {
                $this->forget($id);
                throw $e;
            }

            return $manifest['kept'];
        } finally {
            $this->backups->release($zip, $work);
        }
    }

    /**
     * Every table made anew and filled. Can be run again from any state it
     * was stopped in, and needs no table to be there.
     *
     * @param  bool  $worked  people have worked with the new version since: what it did stays undone
     * @return array<string, string> what was compared with before and is the same
     */
    public function putBack(string $id, bool $worked = false): array
    {
        $work = $this->backups->workFolder();
        $zip = new ZipArchive;
        try {
            $manifest = $this->open($id, $work, $this->file($id), $zip);
            if ($manifest['driver'] !== ($this->isMysql() ? 'mysql' : 'sqlite')) {
                throw new RuntimeException('The snapshot is of another kind of database.');
            }
            // A child that was ended can still hold a table; what goes on in spite of that shows when it is counted.
            if ($this->isMysql()) {
                $this->endOthers();
            }
            $since = $worked ? $this->work->read($this->sinceFile($id), fn (string $table): iterable => $this->rows($zip, $table)) : null;
            $this->plain(function () use ($zip, $manifest): void {
                foreach ($this->tables() as $table) {
                    // A name takes no binding; it comes from the database itself and is quoted.
                    DB::statement('DROP TABLE IF EXISTS '.$this->quoted($table)); // nosemgrep: semgrep.raw-sql-from-variables
                }
                foreach ($manifest['tables'] as $table => $told) {
                    foreach ($told['sql'] as $sql) {
                        DB::connection()->getPdo()->exec($sql);
                    }
                    DB::transaction(fn () => $this->fill($zip, $table));
                }
                foreach ($manifest['sequences'] as $table => $value) {
                    DB::table('sqlite_sequence')->updateOrInsert(['name' => $table], ['seq' => $value]);
                }
                foreach ($manifest['tables'] as $table => $told) {
                    if ($this->read($table) !== ['rows' => $told['rows'], 'hash' => $told['hash']]) {
                        throw new RuntimeException("The table {$table} is not as it was before the update.");
                    }
                }
                foreach ($this->kept() as $name => $value) {
                    if (($manifest['kept'][$name] ?? null) !== $value) {
                        throw new RuntimeException("{$name} is not as it was before the update.");
                    }
                }
            });
            if ($since !== null) {
                $this->afterWork();
                $this->work->keepOut($this->sinceFile($id), $since);
            }
            // Those written since name entries that are gone.
            $this->anchor->putBack($manifest['anchors']);

            return $manifest['kept'];
        } finally {
            $this->backups->release($zip, $work);
        }
    }

    public function forget(string $id): void
    {
        foreach ([$this->file($id), $this->file($id).'.part', $this->keyFile($id), $this->sinceFile($id)] as $file) {
            @unlink($file);
        }
    }

    /** The plain text of a backup or snapshot that was ended in the middle. */
    public function sweep(): void
    {
        try {
            $this->backups->release(null, $this->backups->workFolder());
        } catch (RuntimeException) {
            // A backup runs now: it has done this at its beginning.
        }
    }

    /** The oldest one that lies there, as a time. */
    public static function oldest(): ?int
    {
        $times = array_map(fn (string $file): int => (int) filemtime($file), [...(glob(self::folder().'/*.ptkbak*') ?: []), ...(glob(self::folder().'/*.key') ?: [])]);

        return $times === [] ? null : min($times);
    }

    /** @return array<string, string> */
    private function kept(): array
    {
        $kept = [];
        foreach (app()->tagged(Kept::TAG) as $source) {
            /** @var Kept $source */
            $kept = [...$kept, ...$source->kept()];
        }

        return $kept;
    }

    /**
     * Jobs and mails that waited then have run since: nothing is sent twice.
     * Who stayed signed in signs in again, and access that was given is given anew.
     */
    private function afterWork(): void
    {
        DB::transaction(function (): void {
            foreach (['jobs', 'job_batches', 'password_reset_tokens', 'invitation_tokens'] as $table) {
                if (Schema::hasTable($table)) {
                    DB::table($table)->delete();
                }
            }
            $this->backups->endAccess();
            foreach (app()->tagged(QueuedMails::TAG) as $mails) {
                /** @var QueuedMails $mails */
                $mails->failAfterRestore();
            }
        });
    }

    /**
     * A request that began before the pages were closed would write into
     * tables that are saved or filled already: it is waited for, then ended.
     *
     * @return bool whether nobody else is left
     */
    private function endOthers(int $seconds = 30): bool
    {
        $others = function (): array {
            $mine = DB::scalar('SELECT CONNECTION_ID()');
            $ids = [];
            foreach (DB::select('SHOW PROCESSLIST') as $row) {
                $row = array_change_key_case((array) $row);
                if (($row['db'] ?? null) === DB::connection()->getDatabaseName() && is_numeric($row['id'] ?? null) && $row['id'] != $mine) {
                    $ids[] = (int) $row['id'];
                }
            }

            return $ids;
        };
        for ($end = time() + $seconds; $others() !== [] && time() < $end;) {
            usleep(500_000);
        }
        foreach ($others() as $id) {
            try {
                // An int, and KILL takes no binding.
                DB::statement('KILL '.$id); // nosemgrep: semgrep.raw-sql-from-variables
            } catch (Throwable) {
                // Ended by itself in the meantime, or not ours to end: the next look says which.
            }
        }
        sleep(1);

        return $others() === [];
    }

    /** @return list<string> */
    private function tables(): array
    {
        $tables = array_values(array_diff(Schema::getTableListing($this->isMysql() ? DB::connection()->getDatabaseName() : null, false), ['sqlite_sequence']));
        sort($tables);

        return $tables;
    }

    /** @return list<string> the statements that make the table */
    private function definition(string $table): array
    {
        $rows = $this->isMysql()
            ? array_slice(array_values((array) DB::selectOne('SHOW CREATE TABLE '.$this->quoted($table))), 1, 1)
            : DB::table('sqlite_master')->where('tbl_name', $table)->whereNotNull('sql')->orderByRaw("type = 'table' desc")->pluck('sql')->all();
        $sql = array_values(array_filter($rows, is_string(...)));
        if ($sql === []) {
            throw new RuntimeException("The table {$table} cannot be described.");
        }

        return $sql;
    }

    /** @return array<string, int> where the numbering of ids stands; MySQL has it in the definition */
    private function sequences(): array
    {
        if ($this->isMysql() || ! Schema::hasTable('sqlite_sequence')) {
            return [];
        }
        $sequences = [];
        foreach (DB::table('sqlite_sequence')->get() as $row) {
            if (is_string($row->name) && is_numeric($row->seq)) {
                $sequences[$row->name] = (int) $row->seq;
            }
        }

        return $sequences;
    }

    /**
     * One row at a time, whatever the size of the table.
     *
     * @return array{rows: int, hash: string} the hash does not depend on the order
     */
    private function read(string $table, ?string $file = null): array
    {
        $out = $file === null ? null : fopen($file, 'xb');
        $rows = 0;
        $hash = str_repeat("\0", 32);
        foreach (in_array($table, self::EMPTY, true) ? [] : DB::table($table)->cursor() as $row) {
            $line = json_encode($row, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION)."\n";
            if ($out !== null && ($out === false || fwrite($out, $line) !== strlen($line))) {
                throw new RuntimeException('The disk is full.');
            }
            $hash ^= hash('sha256', $line, true);
            $rows++;
        }
        if ($out !== null && ($out === false || ! fclose($out))) {
            throw new RuntimeException('The disk is full.');
        }

        return ['rows' => $rows, 'hash' => bin2hex($hash)];
    }

    /** @return array{rows: int, hash: string} of the file, as read() counts */
    private function count(ZipArchive $zip, string $table): array
    {
        $rows = 0;
        $hash = str_repeat("\0", 32);
        foreach ($this->lines($zip, $table) as $line) {
            $hash ^= hash('sha256', $line, true);
            $rows++;
        }

        return ['rows' => $rows, 'hash' => bin2hex($hash)];
    }

    private function fill(ZipArchive $zip, string $table): void
    {
        $batch = [];
        $size = 0;
        foreach ($this->lines($zip, $table) as $line) {
            $row = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
            if (! is_array($row)) {
                throw new RuntimeException("The snapshot of {$table} is damaged.");
            }
            /** @var array<string, mixed> $row */
            // Below the limits of placeholders and of one packet.
            if ($batch !== [] && ((count($batch) + 1) * count($row) > 30_000 || count($batch) >= 500 || $size + strlen($line) > 1_000_000)) {
                DB::table($table)->insert($batch);
                [$batch, $size] = [[], 0];
            }
            $batch[] = $row;
            $size += strlen($line);
        }
        if ($batch !== []) {
            DB::table($table)->insert($batch);
        }
    }

    /** @return iterable<array<array-key, mixed>> */
    private function rows(ZipArchive $zip, string $table): iterable
    {
        foreach ($this->lines($zip, $table) as $line) {
            yield (array) json_decode($line, true, flags: JSON_THROW_ON_ERROR);
        }
    }

    /** @return iterable<string> */
    private function lines(ZipArchive $zip, string $table): iterable
    {
        $in = $zip->getStream("tables/{$table}.jsonl");
        if ($in === false) {
            throw new RuntimeException("The snapshot of {$table} is missing.");
        }
        while (($line = fgets($in)) !== false) {
            yield $line;
        }
        fclose($in);
    }

    /** @return array{driver: string, tables: array<string, array{sql: list<string>, rows: int, hash: string}>, sequences: array<string, int>, kept: array<string, string>, anchors: array<string, string>} */
    private function open(string $id, string $work, string $file, ZipArchive $zip): array
    {
        BackupFile::decrypt($file, $work.'/opened.zip', (string) @file_get_contents($this->keyFile($id)));
        if ($zip->open($work.'/opened.zip', ZipArchive::RDONLY) !== true) {
            throw new RuntimeException('The snapshot is damaged.');
        }
        $manifest = json_decode((string) $zip->getFromName('manifest.json'), true);
        if (! is_array($manifest) || ($manifest['format'] ?? null) !== 1) {
            throw new RuntimeException('The snapshot is damaged.');
        }

        /** @var array{driver: string, tables: array<string, array{sql: list<string>, rows: int, hash: string}>, sequences: array<string, int>, kept: array<string, string>, anchors: array<string, string>} $manifest */
        return $manifest;
    }

    /**
     * Without the checks of the database between tables, in UTC so that no
     * hour of the clock change is lost, and without the whole result in memory.
     *
     * @template T
     *
     * @param  callable(): T  $do
     * @return T
     */
    private function plain(callable $do): mixed
    {
        if (! $this->isMysql()) {
            DB::statement('PRAGMA foreign_keys = OFF');
            try {
                return $do();
            } finally {
                DB::statement('PRAGMA foreign_keys = ON');
            }
        }
        $zone = DB::scalar('SELECT @@session.time_zone');
        DB::statement("SET SESSION FOREIGN_KEY_CHECKS = 0, SESSION time_zone = '+00:00'");
        DB::connection()->getPdo()->setAttribute(Mysql::ATTR_USE_BUFFERED_QUERY, false);
        try {
            return $do();
        } finally {
            DB::connection()->getPdo()->setAttribute(Mysql::ATTR_USE_BUFFERED_QUERY, true);
            DB::statement('SET SESSION FOREIGN_KEY_CHECKS = 1, SESSION time_zone = ?', [$zone]);
        }
    }

    private function quoted(string $table): string
    {
        return $this->isMysql() ? '`'.str_replace('`', '``', $table).'`' : '"'.str_replace('"', '""', $table).'"';
    }

    private function isMysql(): bool
    {
        return in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true);
    }

    private function id(string $id): string
    {
        return preg_match(self::ID, $id) === 1 ? $id : throw new RuntimeException('Not a snapshot.');
    }
}
