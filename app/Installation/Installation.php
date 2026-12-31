<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Installation;

use Dotenv\Dotenv;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Encryption\Encrypter;
use Throwable;

/**
 * What projektrack:install and the pages of the installer share (S-1874):
 * the checks of the server and the address, writing .env, and the lock.
 */
class Installation
{
    private const array EXTENSIONS = ['bcmath', 'ctype', 'curl', 'dom', 'fileinfo', 'gd', 'intl', 'mbstring', 'openssl', 'pdo', 'session', 'sodium', 'tokenizer', 'xml', 'xmlreader', 'xmlwriter', 'zip'];

    /** Values of the template that must be replaced. */
    public const string PLACEHOLDER = 'CHANGE-ME';

    public function __construct(private readonly Application $app, private readonly InstallerState $state) {}

    /**
     * Whether the pages of the installer answer: nothing is set up here yet, or they themselves have begun.
     * An installation by the command, by Docker or by an older release never opens them. No query, and
     * for an installation in use no more than one look for a file.
     */
    public function open(): bool
    {
        $bare = $this->bare();

        return ($bare || $this->state->exists()) && ! is_file($this->mark()) && ($bare || $this->state->get('environment') === true);
    }

    /** Whether .env of a finished installation is gone. */
    public function lost(): bool
    {
        return $this->bare() && is_file($this->mark());
    }

    /** No .env, and no settings from elsewhere, for example of a container. */
    private function bare(): bool
    {
        return blank(config('app.key')) && ! is_file($this->app->environmentFilePath());
    }

    /** In storage/app, which goes along to the folder of a newer release and into every backup. */
    private function mark(): string
    {
        return storage_path('app/installed');
    }

    /** Closes the pages of the installer for good, also when .env is lost later. */
    public function close(): void
    {
        if (is_file($this->mark()) || @file_put_contents($this->mark(), now()->toIso8601ZuluString()."\n") !== false) {
            $this->state->forget();
        }
    }

    /** @return list<string> PHP extensions this server lacks */
    public function missingExtensions(string $driver): array
    {
        $extensions = [...self::EXTENSIONS, match ($driver) {
            'mysql', 'mariadb' => 'pdo_mysql',
            'pgsql' => 'pdo_pgsql',
            default => 'pdo_sqlite',
        }];

        return array_values(array_filter($extensions, fn (string $extension): bool => ! extension_loaded($extension)));
    }

    /** @return list<string> folders that are missing or not writable */
    public function unusableFolders(): array
    {
        return array_values(array_filter(
            [storage_path('app'), storage_path('framework'), storage_path('logs'), base_path('bootstrap/cache')],
            fn (string $folder): bool => ! is_dir($folder) || ! is_writable($folder),
        ));
    }

    /** Why the address cannot be used: "missing", "name" (no name with a dot) or "https", null when it can. */
    public function addressProblem(mixed $url): ?string
    {
        $parts = is_string($url) ? parse_url($url) : false;
        $host = is_array($parts) ? ($parts['host'] ?? '') : '';

        return match (true) {
            $host === '' || str_contains($host, self::PLACEHOLDER) => 'missing',
            preg_match('/^([a-z0-9-]+\.)+[a-z][a-z0-9-]*$/i', $host) !== 1 => 'name',
            ($parts['scheme'] ?? '') !== 'https' && ! self::isTestHost($host) => 'https',
            default => null,
        };
    }

    /** Names that never lead to a server on the internet. */
    public static function isTestHost(string $host): bool
    {
        return str_ends_with($host, '.localhost') || str_ends_with($host, '.test');
    }

    /**
     * Writes .env from the template with a new key: never over an existing file, readable by its owner only.
     *
     * @param  array<string, string>  $values  name => value; without them the placeholders stay
     */
    public function writeEnvironment(#[\SensitiveParameter] array $values = []): bool
    {
        $template = file_get_contents(base_path('deploy/amp/env.example'));
        if (! is_string($template)) {
            return false;
        }
        $content = $this->withValues($template, ['APP_KEY' => 'base64:'.base64_encode(Encrypter::generateKey(config()->string('app.cipher')))] + $values);
        if ($content === null) {
            return false;
        }

        $mask = umask(0077);
        $handle = @fopen($this->app->environmentFilePath(), 'x');
        umask($mask);
        if ($handle === false) {
            return false;
        }
        $written = fwrite($handle, $content) === strlen($content);
        fclose($handle);
        if (! $written) {
            // Made by this call: half a file would look like an installation.
            @unlink($this->app->environmentFilePath());
        }

        return $written;
    }

    /**
     * The lines of the names with the values, null when a value would not come back as it was given.
     *
     * @param  array<string, string>  $values
     */
    private function withValues(string $content, #[\SensitiveParameter] array $values): ?string
    {
        foreach ($values as $name => $value) {
            $line = $name.'='.self::quoted($value);
            $content = preg_replace_callback('/^'.$name.'=.*$/m', fn (): string => $line, $content, 1, $found);
            if ($content === null || $found !== 1) {
                return null;
            }
        }
        try {
            $read = Dotenv::parse($content);
        } catch (Throwable) {
            return null;
        }
        foreach ($values as $name => $value) {
            if (($read[$name] ?? null) !== self::kept($value)) {
                return null;
            }
        }

        return $content;
    }

    /**
     * Puts the keys for backups into the .env the pages have written; everything else in it stays.
     *
     * @param  array{public: string, signing: string}  $keys
     */
    public function keepBackupKeys(#[\SensitiveParameter] array $keys): bool
    {
        $file = $this->app->environmentFilePath();
        $content = @file_get_contents($file);
        $content = is_string($content) ? $this->withValues($content, ['BACKUP_PUBLIC_KEY' => $keys['public'], 'BACKUP_SIGNING_KEY' => $keys['signing']]) : null;
        if ($content === null) {
            return false;
        }

        return self::replace($file, $content);
    }

    /** Why the key cannot be changed by a command, null when it can. */
    public function keyProblem(): ?string
    {
        $content = @file_get_contents($this->app->environmentFilePath());
        try {
            $key = is_string($content) ? (Dotenv::parse($content)['APP_KEY'] ?? null) : null;
        } catch (Throwable) {
            $key = null;
        }

        return match (true) {
            blank(config('app.key')) => 'There is no APP_KEY yet: install first.',
            // Docker hands it over; a cached configuration can also be older than the file.
            $key !== config('app.key') => 'APP_KEY does not come from the file .env of this folder. Where it is set, put a new one, and the old one into APP_PREVIOUS_KEYS; start the program again and run this command with --values-only. If .env was changed by hand, run "php artisan config:clear" first.',
            str_contains($key, ',') => 'APP_KEY holds a comma and could not stand in APP_PREVIOUS_KEYS.',
            default => null,
        };
    }

    /** @param  list<string>  $earlier */
    public function changeKey(#[\SensitiveParameter] string $key, #[\SensitiveParameter] array $earlier): bool
    {
        $file = $this->app->environmentFilePath();
        $content = @file_get_contents($file);
        if (! is_string($content)) {
            return false;
        }
        if (preg_match('/^APP_PREVIOUS_KEYS=/m', $content) !== 1) {
            $content = (string) preg_replace('/^APP_KEY=.*$/m', "$0\nAPP_PREVIOUS_KEYS=", $content, 1);
        }
        $content = $this->withValues($content, ['APP_KEY' => $key, 'APP_PREVIOUS_KEYS' => implode(',', $earlier)]);

        return $content !== null && self::replace($file, $content);
    }

    /** Whole or not at all: a request in between never reads half a file. Who may read it stays as it was. */
    private static function replace(string $file, #[\SensitiveParameter] string $content): bool
    {
        // The file can be a link to one outside of the release.
        $file = realpath($file) ?: $file;
        $new = $file.'.new';
        $mask = umask(0077);
        $written = @file_put_contents($new, $content) === strlen($content);
        umask($mask);
        if ($written && PHP_OS_FAMILY !== 'Windows') {
            @chown($new, (int) fileowner($file));
            @chgrp($new, (int) filegroup($file));
            clearstatcache();
            // Another owner or group could shut the web server out.
            $written = fileowner($new) === fileowner($file) && filegroup($new) === filegroup($file) && chmod($new, ((int) fileperms($file)) & 0777);
        }
        $written = $written && @rename($new, $file);
        if (! $written) {
            @unlink($new);
        }

        return $written;
    }

    /** @return array{done: int, total: int} migrations of this release in the database */
    public function tables(): array
    {
        $migrator = $this->app->make(Migrator::class);
        $files = $this->migrations($migrator);
        $ran = $migrator->repositoryExists() ? $migrator->getRepository()->getRan() : [];

        return ['done' => count(array_intersect(array_keys($files), $ran)), 'total' => count($files)];
    }

    /** Makes tables one migration after the other until the seconds are over: a web page has not the time for all. */
    public function makeTables(float $seconds): void
    {
        $until = microtime(true) + $seconds;
        $migrator = $this->app->make(Migrator::class);
        if (! $migrator->repositoryExists()) {
            $migrator->getRepository()->createRepository();
        }
        foreach (array_diff_key($this->migrations($migrator), array_flip($migrator->getRepository()->getRan())) as $file) {
            $migrator->run([$file]);
            if (microtime(true) >= $until) {
                return;
            }
        }
    }

    /** @return array<string, string> name => file, in their order */
    private function migrations(Migrator $migrator): array
    {
        return $migrator->getMigrationFiles([database_path('migrations'), ...$migrator->paths()]);
    }

    private static function quoted(string $value): string
    {
        $value = self::kept($value);

        return preg_match('/\A[A-Za-z0-9+\/=:._@-]*\z/', $value) === 1 ? $value : '"'.strtr($value, ['\\' => '\\\\', '"' => '\\"', '$' => '\\$']).'"';
    }

    /** The framework reads "null", "true" and the like as such and takes quotes around a value away: one more pair keeps it as it is. */
    private static function kept(string $value): string
    {
        return preg_match('/\A(\(?(true|false|null|empty)\)?|([\'"]).*\3)\z/is', $value) === 1 ? '"'.$value.'"' : $value;
    }

    /**
     * One installation or update at a time, by the command and by the page: a second one stops.
     *
     * @return resource|false|null the lock, null while another run holds it, false when the folder is not writable
     */
    public function lock()
    {
        $lock = @fopen(storage_path('framework/install.lock'), 'c');
        if ($lock === false) {
            return false;
        }
        if (! flock($lock, LOCK_EX | LOCK_NB)) {
            fclose($lock);

            return null;
        }

        return $lock;
    }

    /** @param  resource  $lock */
    public function unlock($lock): void
    {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}
