<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Console;

use App\Audit\AuditLog;
use App\Models\Tenant;
use App\Tenancy\TenantContext;
use Dotenv\Dotenv;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Database\Console\Migrations\MigrateCommand;
use Throwable;

/**
 * "php artisan migrate" started by hand or by the Docker entrypoint, with
 * --force or in production (BL-047): the same lock and downgrade guard as
 * projektrack:install, and an existing database is migrated only after a
 * backup or a snapshot. projektrack:install and migrate:fresh call migrate
 * themselves and keep their own checks; a migrate on a development machine
 * (APP_ENV=local, or without --force outside production) stays as it is.
 */
class GuardedMigrate extends MigrateCommand
{
    /** Set by the update script of the Docker stack after its snapshot. */
    public const string SNAPSHOT_TAKEN = 'PROJEKTRACK_SNAPSHOT_TAKEN';

    /** Whether the command line started "migrate" itself, not another command. */
    private static bool $direct = false;

    public static function starting(CommandStarting $event): void
    {
        self::$direct = $event->command === 'migrate';
    }

    public function handle()
    {
        // The mark counts for this run only, also when the run is let through,
        // so a later migrate in the same process (an installation) is not taken for one by hand.
        $direct = self::$direct;
        self::$direct = false;
        if (! $direct || $this->laravel->environment('local') || ($this->option('force') !== true && ! $this->laravel->environment('production'))) {
            return parent::handle();
        }

        // One run at a time, shared with projektrack:install.
        $lock = @fopen(storage_path('framework/install.lock'), 'c');
        if ($lock === false || ! flock($lock, LOCK_EX | LOCK_NB)) {
            if ($lock !== false) {
                fclose($lock);
            }
            $this->components->error('Another installation or update is running. Run the command again when it has finished.');

            return self::FAILURE;
        }

        try {
            try {
                $database = $this->option('database');
                $schema = $this->migrator->usingConnection(is_string($database) ? $database : null, fn (): array => MigrationState::of($this->migrator));
            } catch (Throwable) {
                // No database yet: migrate itself creates or reports it.
                $schema = ['ran' => [], 'pending' => [], 'unknown' => []];
            }
            if ($schema['unknown'] !== []) {
                $this->components->error('The database belongs to a newer release; this one does not know '.count($schema['unknown']).' of its migrations, for example '.$schema['unknown'][0].'. Take that release or a newer one into use. Nothing was changed.');

                return self::FAILURE;
            }
            if ($schema['ran'] !== [] && $schema['pending'] !== []) {
                if (! $this->snapshotTaken()) {
                    $this->components->error('The database has data and '.count($schema['pending']).' migrations of this release are pending. They run only after a backup: on plain hosting with "php artisan projektrack:install", with Docker with "deploy/docker/projektrack update". Nothing was changed.');

                    return self::FAILURE;
                }
                // Who skipped the backup of this command, and for which release.
                foreach (Tenant::query()->get() as $tenant) {
                    $this->laravel->make(TenantContext::class)->run($tenant, fn () => $this->laravel->make(AuditLog::class)->record('install.snapshot_trusted', null, ['version' => config()->string('app.version'), 'pending' => count($schema['pending'])]));
                }
            }

            return parent::handle();
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * Only the environment of the process counts, as the update script sets it
     * for its one container: a line in .env would turn the backup off for good.
     */
    private function snapshotTaken(): bool
    {
        if (getenv(self::SNAPSHOT_TAKEN) !== '1') {
            return false;
        }
        $file = $this->laravel->environmentFilePath();
        if (is_file($file) && array_key_exists(self::SNAPSHOT_TAKEN, Dotenv::parse((string) file_get_contents($file)))) {
            $this->components->warn(self::SNAPSHOT_TAKEN.' in '.$file.' is not honoured; only the update script sets it.');

            return false;
        }

        return true;
    }
}
