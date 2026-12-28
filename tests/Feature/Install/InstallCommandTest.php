<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Backup\BackupFile;
use App\Console\GuardedMigrate;
use App\I18n\StringCatalog;
use App\Models\Tenant;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Database\Events\MigrationsStarted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Notification;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;

/*
 * S-0925 (command line part): installation on plain hosting.
 */

beforeEach(function () {
    $this->dir = sys_get_temp_dir().'/install-'.bin2hex(random_bytes(6));
    mkdir($this->dir);
    // The mark of a finished installation and the lock stay out of the project too (S-1874).
    foreach (['app', 'framework', 'logs'] as $folder) {
        mkdir("{$this->dir}/site/{$folder}", 0700, true);
    }
    app()->useStoragePath($this->dir.'/site');
    app()->useEnvironmentPath($this->dir);
    app()->loadEnvironmentFrom('.env');
    // The compiled strings of this test stay out of the project.
    config(['i18n.cache_path' => $this->dir.'/strings']);
    app()->forgetInstance(StringCatalog::class);
});

afterEach(function () {
    File::deleteDirectory($this->dir);
});

function configured(string $url = 'https://app.example.test'): void
{
    file_put_contents(test()->dir.'/.env', "APP_URL={$url}\n");
    config(['app.url' => $url, 'app.debug' => false]);
}

it('writes an environment file with a generated key on the first run and changes nothing else', function () {
    $tenants = Tenant::query()->count();

    $this->artisan('projektrack:install')->expectsOutputToContain('CHANGE-ME')->assertSuccessful();

    $env = (string) file_get_contents($this->dir.'/.env');
    expect($env)->toMatch('#^APP_KEY=base64:[A-Za-z0-9+/]{43}=$#m')
        ->toContain('APP_ENV=production')
        ->toContain('APP_DEBUG=false')
        ->and(Tenant::query()->count())->toBe($tenants);
});

it('never overwrites an environment file', function () {
    configured();
    $before = file_get_contents($this->dir.'/.env');

    $this->artisan('projektrack:install')->assertSuccessful();
    expect(file_get_contents($this->dir.'/.env'))->toBe($before);
});

it('refuses with a plain reason', function (array $config, string $reason) {
    configured();
    config($config);

    $this->artisan('projektrack:install')->expectsOutputToContain($reason)->assertFailed();
})->with([
    'placeholder' => [['app.url' => 'https://CHANGE-ME'], 'APP_URL is not the address'],
    'no address' => [['app.url' => ''], 'APP_URL is not the address'],
    'host without a dot' => [['app.url' => 'http://localhost'], 'host name with a dot'],
    'address' => [['app.url' => 'http://127.0.0.1:8000'], 'host name with a dot'],
    'http' => [['app.url' => 'http://app.example.com'], 'must start with https'],
    'debug' => [['app.url' => 'https://app.example.com', 'app.debug' => true], 'APP_DEBUG must be false'],
    'no key' => [['app.key' => ''], 'APP_KEY is empty'],
    'broken key' => [['app.key' => 'base64:CHANGE-ME'], 'APP_KEY is not a valid key'],
    'test mode on a reachable host' => [['app.url' => 'https://app.example.com', 'app.env' => 'staging'], 'APP_ENV must be production'],
    'mail placeholder' => [['mail.default' => 'smtp', 'mail.mailers.smtp.host' => 'CHANGE-ME'], 'MAIL_HOST is not filled in'],
]);

it('keeps the data of an existing installation', function () {
    configured();
    Notification::fake();

    $this->artisan('projektrack:install')->expectsOutputToContain('The data is kept')->assertSuccessful();
    Notification::assertNothingSent();
});

it('closes the pages of the installer for an installation of the command too, at its next run (S-1875)', function () {
    configured();
    expect(storage_path('app/installed'))->not->toBeFile();
    file_put_contents(storage_path('app/install-code.txt'), 'AAAAA');

    $this->artisan('projektrack:install')->assertSuccessful();

    expect(storage_path('app/installed'))->toBeFile()->and(storage_path('app/install-code.txt'))->not->toBeFile();
});

// BL-030: one run at a time, no older release over a newer database, a backup first.

it('refuses while another run holds the lock', function () {
    configured();
    $lock = fopen(storage_path('framework/install.lock'), 'c');
    flock($lock, LOCK_EX);

    try {
        $this->artisan('projektrack:install')->expectsOutputToContain('Another installation or update is running')->assertFailed();
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }

    $this->artisan('projektrack:install')->assertSuccessful();
});

it('refuses a database of a newer release and changes nothing', function () {
    configured();
    DB::table('migrations')->insert(['migration' => '2099_01_01_000000_of_a_newer_release', 'batch' => 99]);
    $migrations = DB::table('migrations')->count();

    $this->artisan('projektrack:install')->expectsOutputToContain('belongs to a newer release')->assertFailed();
    expect(DB::table('migrations')->count())->toBe($migrations);
});

/** A release with one migration the database does not have yet. */
function pendingMigration(): string
{
    $dir = test()->dir.'/migrations';
    mkdir($dir);
    file_put_contents($dir.'/2099_01_02_000000_synthetic_pending.php', "<?php\n\nuse Illuminate\\Database\\Migrations\\Migration;\n\nreturn new class extends Migration\n{\n    public function up(): void {}\n};\n");
    app('migrator')->path($dir);

    return '2099_01_02_000000_synthetic_pending';
}

function migrated(string $migration): bool
{
    return DB::table('migrations')->where('migration', $migration)->exists();
}

it('does not migrate an existing database without a backup key', function () {
    configured();
    config(['backup.public_key' => '']);
    $migration = pendingMigration();

    $this->artisan('projektrack:install')->expectsOutputToContain('BACKUP_PUBLIC_KEY is empty')->assertFailed();
    expect(migrated($migration))->toBeFalse();
});

it('backs up an existing database before it migrates', function () {
    configured();
    $storage = $this->dir.'/storage';
    foreach (['app', 'framework', 'logs'] as $folder) {
        mkdir("{$storage}/{$folder}", 0700, true);
    }
    $this->app->useStoragePath($storage);
    $keys = BackupFile::generateKeys();
    config(['backup.public_key' => $keys['public']]);
    $migration = pendingMigration();

    $this->artisan('projektrack:install')->assertSuccessful();

    expect(migrated($migration))->toBeTrue();
    $backups = glob($storage.'/backups/backup-*.ptkbak') ?: [];
    expect($backups)->toHaveCount(1);
    BackupFile::decrypt($backups[0], $this->dir.'/backup.zip', $keys['secret']);
    $zip = new ZipArchive;
    $zip->open($this->dir.'/backup.zip');
    $manifest = json_decode((string) $zip->getFromName('manifest.json'), true);
    $zip->close();
    // The backup holds the database as it was before the migration.
    expect($manifest['migrations'])->not->toBeEmpty()->not->toContain($migration);
})->skip(fn (): bool => DB::connection()->getDriverName() === 'pgsql', 'not on PostgreSQL; the Docker tools do that');

it('does not migrate PostgreSQL when the backup cannot be made', function () {
    configured();
    $storage = $this->dir.'/storage';
    foreach (['app', 'framework', 'logs'] as $folder) {
        mkdir("{$storage}/{$folder}", 0700, true);
    }
    $this->app->useStoragePath($storage);
    config(['backup.public_key' => BackupFile::generateKeys()['public']]);
    $migration = pendingMigration();

    $this->artisan('projektrack:install')->assertFailed();
    expect(migrated($migration))->toBeFalse();
})->skip(fn (): bool => DB::connection()->getDriverName() !== 'pgsql', 'PostgreSQL only');

it('migrates without a backup only when told so', function () {
    configured();
    config(['backup.public_key' => '']);
    $migration = pendingMigration();

    $skipped = fn (): int => DB::table('audit_log')->where('action', 'install.backup_skipped')->count();
    expect($skipped())->toBe(0);

    $this->artisan('projektrack:install', ['--without-backup' => true])->expectsOutputToContain('No backup was made')->assertSuccessful();
    expect(migrated($migration))->toBeTrue()
        // The skipped backup is in the audit log of every company.
        ->and($skipped())->toBe(Tenant::query()->count())
        ->and($skipped())->toBeGreaterThan(0);
});

it('takes log files of an older release away from other accounts', function () {
    configured();
    $storage = $this->dir.'/storage';
    foreach (['app', 'framework', 'logs'] as $folder) {
        mkdir("{$storage}/{$folder}", 0700, true);
    }
    $this->app->useStoragePath($storage);
    $log = $storage.'/logs/laravel-2026-11-30.log';
    file_put_contents($log, 'synthetic');
    // 0444 is also visible on Windows, as the read-only flag.
    chmod($log, 0444);

    $this->artisan('projektrack:install')->assertSuccessful();

    clearstatcache();
    expect(is_writable($log))->toBeTrue();
    if (PHP_OS_FAMILY !== 'Windows') {
        expect(fileperms($log) & 0777)->toBe(0600);
    }
});

it('does not change a file that a link in the log folder points to', function () {
    configured();
    $storage = $this->dir.'/storage';
    foreach (['app', 'framework', 'logs'] as $folder) {
        mkdir("{$storage}/{$folder}", 0700, true);
    }
    $this->app->useStoragePath($storage);
    $target = $this->dir.'/env-synthetic';
    file_put_contents($target, 'synthetic');
    chmod($target, 0444);
    if (! @symlink($target, $storage.'/logs/planted.log')) {
        $this->markTestSkipped('Links cannot be made on this system.');
    }

    $this->artisan('projektrack:install')->assertSuccessful();

    clearstatcache();
    expect(is_writable($target))->toBeFalse();
});

// BL-047: "php artisan migrate --force" by hand and the Docker entrypoint get
// the same lock and downgrade guard, and an existing database is migrated
// only after a backup (projektrack:install) or a snapshot (Docker update).

/** The command line's events, which unit tests leave out: they tell a migrate by hand from a nested one. */
function commandEvents(): void
{
    $kernel = app(ConsoleKernel::class);
    $kernel->rerouteSymfonyCommandEvents();
    $kernel->setArtisan(null);
}

it('refuses a migrate by hand of an existing database and points to projektrack:install', function () {
    commandEvents();
    $migration = pendingMigration();

    $this->artisan('migrate', ['--force' => true])->expectsOutputToContain('projektrack:install')->assertFailed();
    expect(migrated($migration))->toBeFalse();

    // The Docker update sets this after its snapshot, in the process environment only.
    putenv('PROJEKTRACK_SNAPSHOT_TAKEN=1');
    try {
        // A line in .env would skip the backup for good: not honoured.
        file_put_contents($this->dir.'/.env', "PROJEKTRACK_SNAPSHOT_TAKEN=1\n");
        $this->artisan('migrate', ['--force' => true])->expectsOutputToContain('not honoured')->assertFailed();
        expect(migrated($migration))->toBeFalse();

        unlink($this->dir.'/.env');
        $this->artisan('migrate', ['--force' => true])->assertSuccessful();
    } finally {
        putenv('PROJEKTRACK_SNAPSHOT_TAKEN');
    }
    expect(migrated($migration))->toBeTrue()
        ->and(DB::table('audit_log')->where('action', 'install.snapshot_trusted')->count())->toBe(Tenant::query()->count());
});

it('refuses a migrate by hand over a newer database or during an installation', function () {
    commandEvents();
    $this->artisan('migrate', ['--force' => true])->assertSuccessful();

    $lock = fopen(storage_path('framework/install.lock'), 'c');
    flock($lock, LOCK_EX);
    try {
        $this->artisan('migrate', ['--force' => true])->expectsOutputToContain('Another installation or update is running')->assertFailed();
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }

    DB::table('migrations')->insert(['migration' => '2099_01_01_000000_of_a_newer_release', 'batch' => 99]);
    $migrations = DB::table('migrations')->count();
    $this->artisan('migrate', ['--force' => true])->expectsOutputToContain('belongs to a newer release')->assertFailed();
    expect(DB::table('migrations')->count())->toBe($migrations);
});

it('leaves a migrate on a development machine as it is', function () {
    commandEvents();
    $migration = pendingMigration();

    $this->artisan('migrate')->assertSuccessful();
    expect(migrated($migration))->toBeTrue();

    // "composer setup" on a development machine.
    DB::table('migrations')->where('migration', $migration)->delete();
    app()->detectEnvironment(fn (): string => 'local');
    $this->artisan('migrate', ['--force' => true])->assertSuccessful();
    expect(migrated($migration))->toBeTrue();
});

it('shares the lock of the scheduled backup', function () {
    configured();
    $storage = $this->dir.'/storage';
    foreach (['app', 'framework', 'logs'] as $folder) {
        mkdir("{$storage}/{$folder}", 0700, true);
    }
    $this->app->useStoragePath($storage);
    config(['backup.public_key' => BackupFile::generateKeys()['public']]);
    $migration = pendingMigration();
    $scheduled = collect(app(Schedule::class)->events())->first(fn ($event) => str_ends_with((string) $event->command, 'projektrack:backup'));
    expect($scheduled)->not->toBeNull();

    // As on the command line: the migrate inside the installation is not refused.
    commandEvents();

    // The scheduled backup runs: the installation waits for it.
    $scheduled->mutex->create($scheduled);
    try {
        $this->artisan('projektrack:install')->expectsOutputToContain('backup is running')->assertFailed();
        expect(migrated($migration))->toBeFalse();
    } finally {
        $scheduled->mutex->forget($scheduled);
    }

    // The installation backs up and migrates: the scheduled backup skips its turn.
    $held = null;
    Event::listen(MigrationsStarted::class, function () use ($scheduled, &$held): void {
        $held = $scheduled->mutex->exists($scheduled);
    });
    $this->artisan('projektrack:install')->assertSuccessful();
    expect(migrated($migration))->toBeTrue()
        ->and($held)->toBeTrue()
        ->and($scheduled->mutex->exists($scheduled))->toBeFalse();
})->skip(fn (): bool => DB::connection()->getDriverName() === 'pgsql', 'not on PostgreSQL; the Docker tools do that');

// The lock of the scheduled backup lives in the cache tables, which an empty database has not yet.
it('installs into an empty database that also holds the cache', function () {
    configured();
    // A migrate started by hand and let through (no --force) before, in the same
    // process: its mark must not make the migrate inside the installation a guarded one.
    GuardedMigrate::starting(new CommandStarting('migrate', new ArrayInput([]), new NullOutput));
    $this->artisan('migrate')->assertSuccessful();

    $file = $this->dir.'/fresh.sqlite';
    touch($file);
    $default = config('database.default');
    config([
        'database.connections.fresh' => ['driver' => 'sqlite', 'database' => $file, 'prefix' => '', 'foreign_key_constraints' => true],
        'database.default' => 'fresh',
        'cache.default' => 'database',
        'cache.stores.database.connection' => 'fresh',
        'cache.stores.database.lock_connection' => 'fresh',
    ]);
    app('cache')->forgetDriver('database');

    try {
        $this->artisan('projektrack:install', ['--slug' => 'fresh', '--name' => 'Fresh d.o.o.', '--admin-email' => 'admin@example.test', '--admin-name' => 'Fresh Admin'])->assertSuccessful();
        expect(DB::connection('fresh')->table('tenants')->count())->toBe(1)
            ->and(storage_path('app/installed'))->toBeFile();
    } finally {
        // The test database is rolled back on its own connection.
        config(['database.default' => $default, 'cache.default' => 'array']);
        DB::purge('fresh');
    }
});

// The first installation itself is tested on Apache (tests/amp/install.sh).

it('drains the database queue from the one cron entry, and only that queue', function () {
    $event = collect(app(Schedule::class)->events())->first(fn ($event) => str_contains((string) $event->command, 'queue:work'));
    expect($event)->not->toBeNull()->and($event->expression)->toBe('* * * * *');

    config(['queue.default' => 'database']);
    expect($event->filtersPass(app()))->toBeTrue();
    config(['queue.default' => 'redis']);
    expect($event->filtersPass(app()))->toBeFalse();
});
