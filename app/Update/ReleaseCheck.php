<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Update;

use App\Console\MigrationState;
use App\Doctor\CheckResults;
use App\Doctor\Doctor;
use Carbon\CarbonImmutable;
use FilesystemIterator;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;
use Throwable;

/**
 * Whether the release in the folder will work here (S-1877). Every problem
 * has a key of core:updates.problem, which says what to do.
 *
 * @phpstan-type Problem array{key: string, args: array<string, int|string>}
 * @phpstan-type Result array{at: string, zip: string, stamp: string, from: string, to: string, problems: list<Problem>, migrations: int, minutes: int, closed: int, notes?: array<string, string>, changed: array{known: bool, count: int, names: list<string>}}
 */
final class ReleaseCheck
{
    /** Holds the version of PHP of the web server and the owner of its files; the scheduler checks within a minute. */
    public const string REQUESTED_KEY = 'update.check.requested';

    public const string RESULT_KEY = 'update.check';

    public const string RUNNING_KEY = 'update.check.running';

    private const int NAMES = 20;

    /** Bytes of the notes of all languages: the column of the result holds 65,535 on MySQL. */
    private const int MAX_NOTES = 45_000;

    /** Far more than a release needs. */
    private const int MAX_ZIP = 500_000_000;

    public function __construct(
        private readonly Place $place,
        private readonly VersionList $versions,
        private readonly Migrator $migrator,
        private readonly Doctor $doctor,
        private readonly Factory $http,
        private readonly CheckResults $results,
    ) {}

    /**
     * @param  int|null  $webUser  owner of the files the web server writes
     * @return Result
     */
    public function run(string $webPhp, ?int $webUser = null): array
    {
        $result = $this->check($webPhp);
        if ($webUser !== null && $webUser !== self::user()) {
            $result['problems'][] = $this->problem('user');
        }
        $this->results->put(self::RESULT_KEY, $result);

        return $result;
    }

    /** Owner of the files this process writes. */
    public static function user(): ?int
    {
        $file = tmpfile();
        $owner = $file === false ? null : (fstat($file)['uid'] ?? null);

        return $owner;
    }

    /** @return Result|null the last result, as long as it is about the file that lies there now */
    public function last(): ?array
    {
        $kept = $this->results->get(self::RESULT_KEY)['result'] ?? null;
        $package = ReleasePackage::newest(VersionList::folder());
        if ($kept === null || $package === null || ($kept['stamp'] ?? null) !== $this->stamp($package) || ($kept['from'] ?? null) !== config('app.version')) {
            return null;
        }

        /** @var Result $kept */
        return $kept;
    }

    /** A checked copy only this installation can change; what is unpacked comes from it. */
    public function take(string $folder): ReleasePackage
    {
        $package = ReleasePackage::newest(VersionList::folder())?->copyTo($folder.'/work') ?? throw new RuntimeException('none');
        $problem = $package->genuine() ? $this->fits($package) : 'unsigned';
        if ($problem !== null) {
            File::deleteDirectory($folder.'/work');
            throw new RuntimeException($problem);
        }

        return $package;
    }

    /** @return Result */
    private function check(string $webPhp): array
    {
        $this->fetch();
        $package = ReleasePackage::newest(VersionList::folder());
        $result = [
            'at' => CarbonImmutable::now('UTC')->toIso8601String(), 'zip' => $package === null ? '' : basename($package->zip), 'stamp' => $package === null ? '' : $this->stamp($package),
            'from' => config()->string('app.version'), 'to' => '', 'problems' => [], 'migrations' => 0, 'minutes' => 0, 'closed' => 0, 'notes' => [],
            'changed' => ['known' => false, 'count' => 0, 'names' => []],
        ];
        $genuine = $package?->genuine() ?? false;
        if ($package !== null && $genuine) {
            // Kept with the result: the page says nothing of a file that is not genuine, and never opens it.
            $result = ['to' => $package->version, 'notes' => $this->notes($package)] + $result;
        }
        $problem = match (true) {
            config('database.connections.'.config()->string('database.default').'.driver') === 'pgsql' => 'postgresql',
            $package === null => 'none',
            ! $genuine => 'unsigned',
            default => $this->fits($package),
        };
        if ($problem !== null) {
            return ['problems' => [$this->problem($problem)]] + $result;
        }

        assert($package !== null);
        $files = $package->files();
        $database = $this->databaseSize();
        $stored = $this->storedSize();
        preg_match_all('#^(?:.*/)?[Mm]igrations/(\d{4}_\d{2}_\d{2}_\d{6}_\w+)\.php$#m', implode("\n", array_keys($files)), $found);
        $schema = MigrationState::of($this->migrator);
        // Backup and snapshot are written as plain text first, then encrypted, beside each other.
        $need = array_sum($files) + (int) filesize($package->zip) + 4 * $database + 2 * $stored;

        return [
            'problems' => [...$this->server($need), ...$this->php($package, $webPhp), ...$this->installation($schema)],
            'migrations' => count(array_diff($found[1], $schema['ran'])),
            // Measured in the CI with 100,000 entries of time and rounded up: the database is read three times and written once.
            'minutes' => 3 + intdiv($database, 50_000_000) + intdiv($stored, 500_000_000),
            'closed' => 2 + intdiv($database, 50_000_000),
            'changed' => $this->changed(),
        ] + $result;
    }

    /** @return array<string, string> the notes of this version by language */
    private function notes(ReleasePackage $package): array
    {
        $folder = 'resources/release-notes/'.implode('.', array_slice(explode('.', $package->version), 0, 2)).'/';
        $notes = [];
        $left = self::MAX_NOTES;
        // English first: it stands in for a language that has none, or no room.
        foreach (array_unique(['en', ...array_map(basename(...), glob(lang_path('*'), GLOB_ONLYDIR) ?: [])]) as $locale) {
            $text = mb_scrub($package->read($folder.$locale.'.md', self::MAX_NOTES) ?? '');
            $size = strlen(json_encode($text, JSON_THROW_ON_ERROR));
            if ($text !== '' && $size <= $left) {
                $notes[$locale] = $text;
                $left -= $size;
            }
        }

        return $notes;
    }

    private function fits(ReleasePackage $package): ?string
    {
        if (! version_compare($package->version, config()->string('app.version'), '>')) {
            return 'version';
        }
        foreach (glob($this->place->base.'/ee/modules/*/module.json') ?: [] as $module) {
            if ($package->read('ee/modules/'.basename(dirname($module)).'/module.json') === null) {
                return 'edition';
            }
        }

        return null;
    }

    /** @return list<Problem> */
    private function server(int $need): array
    {
        $problems = [];
        if (Updates::active($this->place)) {
            $problems[] = $this->problem('running');
        } elseif (is_dir($this->place->work().'/old')) {
            $problems[] = $this->problem('previous');
        }
        if ($this->place->freeSpace() < $need) {
            $problems[] = $this->problem('space', ['need' => (int) ceil($need / 1_000_000), 'have' => intdiv($this->place->freeSpace(), 1_000_000)]);
        }
        $missing = $this->place->missing();
        if ($missing !== [] || ! $this->place->startsProcess()) {
            $problems[] = $this->problem('process', ['name' => implode(', ', $missing ?: ['proc_open'])]);
        }
        if (str_replace('\\', '/', storage_path()) !== str_replace('\\', '/', $this->place->base.'/storage')) {
            $problems[] = $this->problem('storage');
        }
        $folder = $this->place->movable();
        if ($folder !== null) {
            $problems[] = $this->problem('folder', ['name' => $folder]);
        }
        $status = $this->answer();
        if ($status !== 200) {
            $problems[] = $this->problem('unreachable', ['name' => $this->doctor->defaultBase()]);
        }

        return $problems;
    }

    /** @return list<Problem> */
    private function php(ReleasePackage $package, string $webPhp): array
    {
        $needs = json_decode($package->read('composer.json') ?? '', true);
        $needs = is_array($needs) && is_array($needs['require'] ?? null) ? $needs['require'] : [];
        $php = is_string($needs['php'] ?? null) ? $needs['php'] : '';
        $from = preg_match('/>=\s*([\d.]+)/', $php, $least) === 1 ? $least[1] : '0';
        $before = preg_match('/<\s*([\d.]+)/', $php, $most) === 1 ? $most[1] : '999';
        $problems = [];
        foreach (['cli' => PHP_VERSION, 'web' => $webPhp] as $where => $have) {
            if (version_compare($have, $from, '<') || version_compare($have, $before, '>=')) {
                $problems[] = $this->problem('php', ['need' => version_compare($have, $from, '<') ? $from : '< '.$before, 'have' => $have, 'where' => $where]);
            }
        }
        foreach (array_keys($needs) as $name) {
            if (str_starts_with((string) $name, 'ext-') && ! extension_loaded(substr((string) $name, 4))) {
                $problems[] = $this->problem('extension', ['name' => substr((string) $name, 4)]);
            }
        }

        return $problems;
    }

    /**
     * @param  array{ran: list<string>, pending: list<string>, unknown: list<string>}  $schema
     * @return list<Problem>
     */
    private function installation(array $schema): array
    {
        $problems = [];
        $driver = config('database.connections.'.config()->string('database.default').'.driver');
        // A database that is a file in a folder of the program would change places with that folder.
        $file = str_replace('\\', '/', $driver === 'sqlite' ? DB::connection()->getDatabaseName() : '');
        if (! in_array($driver, ['mysql', 'mariadb', 'sqlite'], true) || (str_starts_with($file, $this->place->base.'/') && ! str_starts_with($file, $this->place->base.'/storage/'))) {
            $problems[] = $this->problem('database');
        }
        $tables = $this->doctor->transactions();
        if ($tables !== null && ! $tables->ok) {
            $problems[] = $this->problem('engine', ['name' => $tables->detail ?? '']);
        }
        if (! is_string(config('backup.public_key')) || config('backup.public_key') === '') {
            $problems[] = $this->problem('backup_key');
        }
        if (is_file($this->place->base.'/storage/framework/down')) {
            $problems[] = $this->problem('down');
        }
        if ($schema['pending'] !== [] || $schema['unknown'] !== []) {
            $problems[] = $this->problem('unfinished');
        }

        return $problems;
    }

    /** What the server says about itself over the web, as the update asks it later. */
    private function answer(): ?int
    {
        try {
            return $this->http->withoutRedirecting()->connectTimeout(10)->timeout(30)->get($this->doctor->defaultBase().'/login')->status();
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Files that differ from the release that runs, or came beside them into
     * its folders. What lies next to the folders of the program stays anyway.
     *
     * @return array{known: bool, count: int, names: list<string>}
     */
    private function changed(): array
    {
        $hashes = ReleasePackage::hashes($this->place->base);
        if ($hashes === []) {
            return ['known' => false, 'count' => 0, 'names' => []];
        }
        $names = [];
        foreach ($hashes as $path => $hash) {
            $file = $this->place->base.'/'.$path;
            if (! is_file($file) || hash_file('sha256', $file) !== $hash) {
                $names[] = $path;
            }
        }
        $folders = array_unique(array_map(fn (string $path): string => implode('/', array_slice(explode('/', $path), 0, str_starts_with($path, 'public/') ? 2 : 1)), array_keys($hashes)));
        foreach ($folders as $folder) {
            if (! is_dir($this->place->base.'/'.$folder) || $folder === 'storage') {
                continue;
            }
            /** @var SplFileInfo $file */
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->place->base.'/'.$folder, FilesystemIterator::SKIP_DOTS | FilesystemIterator::UNIX_PATHS)) as $file) {
                $path = substr($file->getPathname(), strlen($this->place->base) + 1);
                if (! isset($hashes[$path]) && ! str_starts_with($path, 'bootstrap/cache/')) {
                    $names[] = $path;
                }
            }
        }
        sort($names);

        return ['known' => true, 'count' => count($names), 'names' => array_slice($names, 0, self::NAMES)];
    }

    /** The files of the newest version, where the operator lets the program look outside. */
    private function fetch(): void
    {
        $list = $this->versions->on() ? $this->versions->read()['list'] : null;
        $newest = $list === null ? null : ($this->versions->newer($list)[0] ?? null);
        $here = ReleasePackage::newest(VersionList::folder());
        // A file that is not genuine does not count: a bad one would keep every later version away.
        if ($newest === null || $newest['files'] === null || ($here !== null && version_compare($here->version, $newest['version'], '>=') && $here->genuine())) {
            return;
        }
        $names = ['projektrack-'.$newest['version'].'.zip', 'SHA256SUMS', 'SHA256SUMS.sig'];
        // Beside the others under their own names, until it is known that they are genuine.
        $parts = VersionList::folder().'/fetched';
        try {
            File::deleteDirectory($parts);
            File::makeDirectory($parts, 0700);
            foreach ($names as $name) {
                $most = str_ends_with($name, '.zip') ? self::MAX_ZIP : VersionList::MAX_BYTES;
                $part = $parts.'/'.$name;
                $answer = $this->http->withUserAgent('updates')->withoutRedirecting()->connectTimeout(10)->timeout(900)->withOptions(VersionList::atMost($most))->sink($part)->get($newest['files'].'/'.$name);
                if ($answer->status() !== 200 || filesize($part) > $most) {
                    throw new RuntimeException('Not the file, or more than there may be.');
                }
            }
            if (ReleasePackage::newest($parts)?->genuine() !== true) {
                throw new RuntimeException('Not genuine.');
            }
            foreach (array_reverse($names) as $name) {
                rename($parts.'/'.$name, VersionList::folder().'/'.$name);
            }
        } catch (Throwable) {
            // Then the files are put there by hand, or the next check fetches them again.
        } finally {
            File::deleteDirectory($parts);
        }
    }

    private function databaseSize(): int
    {
        try {
            $size = array_sum(array_map(fn (array $table): int => (int) ($table['size'] ?? 0), Schema::getTables(DB::connection()->getDriverName() === 'sqlite' ? null : DB::connection()->getDatabaseName())));

            return max($size, 1_000_000);
        } catch (Throwable) {
            return 1_000_000;
        }
    }

    private function storedSize(): int
    {
        $size = 0;
        /** @var SplFileInfo $file */
        foreach (is_dir(storage_path('app')) ? new RecursiveIteratorIterator(new RecursiveDirectoryIterator(storage_path('app'), FilesystemIterator::SKIP_DOTS)) : [] as $file) {
            $size += $file->isFile() ? (int) $file->getSize() : 0;
        }

        return $size;
    }

    private function stamp(ReleasePackage $package): string
    {
        return basename($package->zip).'|'.filesize($package->zip).'|'.filemtime($package->zip);
    }

    /**
     * @param  array<string, int|string>  $args
     * @return Problem
     */
    private function problem(string $key, array $args = []): array
    {
        return ['key' => $key, 'args' => $args];
    }
}
