<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Console\Commands;

use App\Audit\AuditLog;
use App\Console\MigrationState;
use App\Licensing\Trial;
use App\Models\Tenant;
use App\Tenancy\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Installs on plain hosting from the release ZIP (S-0925, without the web
 * installer). The first run writes .env with a generated key; after the
 * operator filled it in, the second run checks the requirements, migrates and
 * creates the tenant with its first administrator. Running it again is safe
 * and is also how a newer ZIP is taken into use: one run at a time, never an
 * older release over a newer database, and a backup before an existing
 * database is migrated (BL-030).
 */
class Install extends Command
{
    private const array EXTENSIONS = ['bcmath', 'ctype', 'curl', 'dom', 'fileinfo', 'gd', 'intl', 'mbstring', 'openssl', 'pdo', 'session', 'sodium', 'tokenizer', 'xml', 'xmlreader', 'xmlwriter', 'zip'];

    /** Values of the template that must be replaced. */
    private const string PLACEHOLDER = 'CHANGE-ME';

    protected $signature = 'projektrack:install
        {--slug= : Short technical name of the company, for example "acme"}
        {--name= : Company name shown to users}
        {--admin-email= : Address of the first administrator}
        {--admin-name= : Name of the first administrator}
        {--locale=bs : Default language}
        {--country=BA : Country code (ISO 3166-1 alpha-2)}
        {--currency=BAM : Base currency (ISO 4217)}
        {--timezone=Europe/Sarajevo : Time zone}
        {--trial : Start the 30 days of Business with a new installation}
        {--without-backup : Migrate an existing database without a backup first, only after a backup of your own}';

    protected $description = 'Install on plain hosting, or take a newer release into use';

    public function handle(): int
    {
        $env = $this->laravel->environmentFilePath();

        if (! is_file($env)) {
            return $this->writeEnvironment($env);
        }

        $problems = $this->problems();
        if ($problems !== []) {
            foreach ($problems as $problem) {
                $this->error($problem);
            }
            $this->line('Nothing was changed. Fix this in '.$env.' or on the server and run the command again.');

            return self::FAILURE;
        }

        // One run at a time: a second one (a double start, cron and operator) stops.
        $lock = @fopen(storage_path('framework/install.lock'), 'c');
        if ($lock === false) {
            $this->error('The folder '.storage_path('framework').' is not writable.');

            return self::FAILURE;
        }
        if (! flock($lock, LOCK_EX | LOCK_NB)) {
            fclose($lock);
            $this->error('Another installation or update is running. Run the command again when it has finished.');

            return self::FAILURE;
        }

        try {
            return $this->install();
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private function install(): int
    {
        $this->tightenLogFiles();

        $schema = $this->schema();
        if ($schema['unknown'] !== []) {
            $this->error('The database belongs to a newer release; this one does not know '.count($schema['unknown']).' of its migrations, for example '.$schema['unknown'][0].'. Take that release or a newer one into use. Nothing was changed.');

            return self::FAILURE;
        }
        // The scheduled backup skips its turn while this run backs up and migrates (BL-047).
        // Not on an empty database: nothing to back up, and the tables of the lock come with the migrations.
        $scheduled = $schema['ran'] !== [] ? $this->scheduledBackup() : null;
        if ($scheduled !== null && ! $scheduled->mutex->create($scheduled)) {
            $this->error('A scheduled backup is running. Run the command again when it has finished. Nothing was changed.');

            return self::FAILURE;
        }
        try {
            // An existing database is migrated only after a backup.
            if ($schema['ran'] !== [] && $schema['pending'] !== [] && ! $this->backup()) {
                return self::FAILURE;
            }

            foreach (['migrate' => ['--force' => true], 'projektrack:permissions:sync' => [], 'projektrack:strings:cache' => []] as $command => $arguments) {
                if ($this->call($command, $arguments) !== self::SUCCESS) {
                    $this->error("{$command} failed. Fix the cause and run the command again.");

                    return self::FAILURE;
                }
            }
        } finally {
            if ($scheduled !== null) {
                $scheduled->mutex->forget($scheduled);
            }
        }

        if (Tenant::query()->exists()) {
            $this->info('Installed. The data is kept; nothing else was changed.');

            return self::SUCCESS;
        }

        $host = (string) parse_url(config()->string('app.url'), PHP_URL_HOST);

        $created = $this->call('projektrack:tenant:create', [
            '--domain' => $host,
            ...array_combine(
                ['--slug', '--name', '--admin-email', '--admin-name', '--locale', '--country', '--currency', '--timezone'],
                array_map(fn (string $name) => $this->option($name), ['slug', 'name', 'admin-email', 'admin-name', 'locale', 'country', 'currency', 'timezone']),
            ),
        ]);
        if ($created === self::SUCCESS && $this->option('trial') === true && $this->laravel->make(Trial::class)->start()) {
            $this->info('The trial of Business runs for '.Trial::DAYS.' days. Switch its modules on in Admin > Modules.');
        }

        return $created;
    }

    /**
     * Log files of older releases were written readable by everybody. Only
     * files of this user can be changed; the others stay as they are.
     */
    private function tightenLogFiles(): void
    {
        $mode = config('logging.channels.single.permission');
        if (! is_int($mode)) {
            return;
        }

        foreach (glob(storage_path('logs').'/*.log') ?: [] as $file) {
            // A link could point to any file of this user, such as .env.
            if (is_link($file) || ! is_file($file)) {
                continue;
            }
            @chmod($file, $mode);
        }
    }

    /**
     * Migrations of the database against those of this release.
     *
     * @return array{ran: list<string>, pending: list<string>, unknown: list<string>}
     */
    private function schema(): array
    {
        return MigrationState::of($this->laravel->make(Migrator::class));
    }

    /** The daily backup of routes/console.php, with its overlap lock. */
    private function scheduledBackup(): ?Event
    {
        foreach ($this->laravel->make(Schedule::class)->events() as $event) {
            if (str_ends_with((string) $event->command, 'projektrack:backup')) {
                return $event;
            }
        }

        return null;
    }

    private function backup(): bool
    {
        if ($this->option('without-backup') === true) {
            foreach (Tenant::query()->get() as $tenant) {
                $this->laravel->make(TenantContext::class)->run($tenant, fn () => $this->laravel->make(AuditLog::class)->record('install.backup_skipped', null, ['version' => config()->string('app.version')]));
            }
            $this->warn('No backup was made (--without-backup).');

            return true;
        }

        $key = config('backup.public_key');
        if (! is_string($key) || $key === '') {
            $this->error('The database is migrated to this release, and a backup comes first, but BACKUP_PUBLIC_KEY is empty. Run projektrack:backup:key and set the key in .env. After a backup of your own (for example in the hosting panel), --without-backup skips this one. Nothing was changed.');

            return false;
        }

        if ($this->call('projektrack:backup') !== self::SUCCESS) {
            $this->error('The backup failed, so nothing was migrated. Fix the cause and run the command again.');

            return false;
        }

        return true;
    }

    private function writeEnvironment(string $env): int
    {
        $template = file_get_contents(base_path('deploy/amp/env.example'));
        $key = 'base64:'.base64_encode(Encrypter::generateKey(config()->string('app.cipher')));

        // Never over an existing file, and readable by its owner only.
        $mask = umask(0077);
        $handle = is_string($template) ? @fopen($env, 'x') : false;
        umask($mask);
        if ($handle === false || fwrite($handle, str_replace('APP_KEY=', 'APP_KEY='.$key, $template)) === false) {
            $this->error("{$env} cannot be written.");

            return self::FAILURE;
        }
        fclose($handle);

        $this->info("Written {$env}.");
        $this->line('Replace every '.self::PLACEHOLDER.' in it, keep a copy of APP_KEY in a safe place, and run the command again.');

        return self::SUCCESS;
    }

    /** @return list<string> */
    private function problems(): array
    {
        $problems = [];
        $extensions = [...self::EXTENSIONS, match (config('database.default')) {
            'mysql', 'mariadb' => 'pdo_mysql',
            'pgsql' => 'pdo_pgsql',
            default => 'pdo_sqlite',
        }];

        foreach ($extensions as $extension) {
            if (! extension_loaded($extension)) {
                $problems[] = "The PHP extension {$extension} is missing. Enable it in the hosting panel.";
            }
        }

        foreach ([storage_path('app'), storage_path('framework'), storage_path('logs'), base_path('bootstrap/cache')] as $folder) {
            if (! is_dir($folder) || ! is_writable($folder)) {
                $problems[] = "The folder {$folder} is missing or not writable.";
            }
        }

        // Scheduled tasks start each job as a process.
        if (! function_exists('proc_open')) {
            $problems[] = 'PHP does not allow proc_open. Enable it in the hosting panel for the command line.';
        }

        $key = config('app.key');
        if (! is_string($key) || $key === '') {
            $problems[] = 'APP_KEY is empty.';
        } elseif (! Encrypter::supported((string) base64_decode(Str::after($key, 'base64:'), true), config()->string('app.cipher'))) {
            $problems[] = 'APP_KEY is not a valid key.';
        }

        $url = config('app.url');
        $parts = is_string($url) ? parse_url($url) : false;
        $host = is_array($parts) ? ($parts['host'] ?? '') : '';
        $scheme = is_array($parts) ? ($parts['scheme'] ?? '') : '';
        $local = str_ends_with($host, '.localhost') || str_ends_with($host, '.test');
        if ($host === '' || str_contains($host, self::PLACEHOLDER)) {
            $problems[] = 'APP_URL is not the address of this installation.';
        } elseif (preg_match('/^([a-z0-9-]+\.)+[a-z][a-z0-9-]*$/i', $host) !== 1) {
            $problems[] = 'APP_URL needs a host name with a dot, for example app.example.com; on a test machine test.localhost.';
        } elseif ($scheme !== 'https' && ! $local) {
            $problems[] = 'APP_URL must start with https://.';
        }
        if (config('app.debug') === true && ! $local) {
            $problems[] = 'APP_DEBUG must be false.';
        }
        if (config('app.env') !== 'production' && ! $local) {
            $problems[] = 'APP_ENV must be production.';
        }
        if (config('mail.default') === 'smtp') {
            foreach (['mail.mailers.smtp.host' => 'MAIL_HOST', 'mail.mailers.smtp.username' => 'MAIL_USERNAME', 'mail.mailers.smtp.password' => 'MAIL_PASSWORD', 'mail.from.address' => 'MAIL_FROM_ADDRESS'] as $path => $name) {
                $value = config($path);
                if (is_string($value) && str_contains($value, self::PLACEHOLDER)) {
                    $problems[] = "{$name} is not filled in.";
                }
            }
        }

        if ($problems === []) {
            try {
                DB::connection()->getPdo();
            } catch (Throwable) {
                // The message of the driver can hold the account; it is not shown.
                $problems[] = 'The database does not answer. Check the DB_ values.';
            }
        }

        return $problems;
    }
}
