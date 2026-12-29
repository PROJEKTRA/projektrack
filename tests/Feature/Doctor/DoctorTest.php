<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Authorization\RoleManager;
use App\Doctor\DatabaseTimeZone;
use App\Doctor\Doctor;
use App\Doctor\Finding;
use App\Doctor\FindingSource;
use App\Doctor\LanguageData;
use App\Files\MalwareScan;
use App\Http\Middleware\SetSecurityHeaders;
use App\Models\AuditEntry;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Notifications\TestMail;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Request as HttpRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Pdo\Mysql;

/*
 * S-0988: projektrack doctor checks a live installation from outside.
 */

const DOCTOR_BASE = 'https://work.example.com';

/** Headers of a well-configured installation. */
function goodHeaders(): array
{
    return [
        'X-Robots-Tag' => SetSecurityHeaders::ROBOTS,
        'Referrer-Policy' => 'no-referrer',
        'Content-Security-Policy' => "default-src 'self'; frame-ancestors 'none'",
        'Strict-Transport-Security' => 'max-age=31536000',
        'Server' => 'Apache',
    ];
}

/** @param array<string, mixed> $overrides url pattern => response */
function fakeInstance(array $overrides = []): void
{
    // Overrides replace defaults; the catch-all stays last, because the first match wins.
    $routes = [
        DOCTOR_BASE.'/login' => Http::response('<html><title>Sign in</title></html>', 200, goodHeaders()),
        DOCTOR_BASE.'/robots.txt' => Http::response("User-agent: *\nDisallow: /\n", 200, goodHeaders()),
        DOCTOR_BASE.'/health' => Http::response('OK', 200, goodHeaders()),
        DOCTOR_BASE.'/build/*' => Http::response('x', 200, goodHeaders()),
        'http://work.example.com/login' => Http::response('', 301, ['Location' => DOCTOR_BASE.'/login']),
        ...$overrides,
    ];
    $catchAll = $routes['*'] ?? Http::response('<html>Not found</html>', 404, goodHeaders());
    unset($routes['*']);

    Http::fake([...$routes, '*' => $catchAll]);
}

/** A production server: debug off, production environment. */
function inProduction(): void
{
    config(['app.debug' => false, 'mail.default' => 'smtp']);
    app()->detectEnvironment(fn (): string => 'production');
}

/** @param list<Finding> $findings */
function failing(array $findings): array
{
    return array_values(array_map(fn (Finding $f): string => $f->check, array_filter($findings, fn (Finding $f): bool => ! $f->ok)));
}

/** A virus scanner that passes the check once, as a well-configured installation has one. */
function workingScanner(): void
{
    config(['uploads.clamd' => 'unix:///fake']);
    $replies = ["PONG\0", "stream: Win.Test.EICAR_HDB-1 FOUND\0"];
    app()->instance(MalwareScan::class, new MalwareScan('unix:///fake', 5, function () use (&$replies) {
        [$ours, $theirs] = stream_socket_pair(PHP_OS_FAMILY === 'Windows' ? STREAM_PF_INET : STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        fwrite($theirs, (string) array_shift($replies));
        stream_socket_shutdown($theirs, STREAM_SHUT_WR);
        $GLOBALS['clamdPeers'][] = $theirs;

        return $ours;
    }));
}

function doctorAdmin(): User
{
    $admin = User::factory()->withTwoFactor()->create(['locale' => 'en']);
    app(RoleManager::class)->assign($admin, Role::query()->where('key', 'admin')->firstOrFail());

    return $admin;
}

it('finds nothing wrong on a well-configured installation', function () {
    inProduction();
    workingScanner();
    fakeInstance();

    expect(failing(app(Doctor::class)->run(DOCTOR_BASE)))->toBe([]);
});

it('reports what a visitor could see or reach', function (array $override, string $check) {
    inProduction();
    fakeInstance($override);

    expect(failing(app(Doctor::class)->run(DOCTOR_BASE)))->toContain($check);
})->with([
    'no robots header' => [fn () => [DOCTOR_BASE.'/login' => Http::response('<html></html>', 200, ['Referrer-Policy' => 'no-referrer'])], 'robots_header'],
    'server version' => [fn () => [DOCTOR_BASE.'/login' => Http::response('<html></html>', 200, [...goodHeaders(), 'Server' => 'Apache/2.4.58 (Ubuntu)'])], 'server_signature'],
    'powered by' => [fn () => [DOCTOR_BASE.'/login' => Http::response('<html></html>', 200, [...goodHeaders(), 'X-Powered-By' => 'PHP/8.4.1'])], 'powered_by'],
    'product name' => [fn () => [DOCTOR_BASE.'/login' => Http::response('<html>Welcome to Projektrack</html>', 200, goodHeaders())], 'fingerprint'],
    'product name on 404' => [fn () => ['*' => Http::response('<html>Laravel</html>', 404, goodHeaders())], 'fingerprint'],
    'sign-in page fails' => [fn () => [DOCTOR_BASE.'/login' => Http::response('Not Found', 404, goodHeaders())], 'reachable'],
    'robots.txt allows' => [fn () => [DOCTOR_BASE.'/robots.txt' => Http::response("User-agent: *\nAllow: /\n", 200, goodHeaders())], 'robots_txt'],
    '.env readable' => [fn () => [DOCTOR_BASE.'/.env' => Http::response('APP_KEY=base64:x', 200)], 'web_root'],
    '.git readable' => [fn () => [DOCTOR_BASE.'/.git/config' => Http::response('[core]', 200)], 'web_root'],
    'database readable' => [fn () => [DOCTOR_BASE.'/database/database.sqlite' => Http::response('SQLite format 3', 200)], 'web_root'],
    'stack trace on 404' => [fn () => ['*' => Http::response('Error #0 /var/www/app/Http/Kernel.php:12', 500)], 'error_pages'],
    'static files without headers' => [fn () => [DOCTOR_BASE.'/build/*' => Http::response('x', 200)], 'asset_headers'],
    'health check gone' => [fn () => [DOCTOR_BASE.'/health' => Http::response('Not Found', 404)], 'health'],
    'plain HTTP served' => [fn () => ['http://work.example.com/login' => Http::response('<html></html>', 200, goodHeaders())], 'https_redirect'],
    'plain HTTP redirected to plain HTTP' => [fn () => ['http://work.example.com/login' => Http::response('', 301, ['Location' => 'http://work.example.com/login'])], 'https_redirect'],
    'plain HTTP redirected to another host' => [fn () => ['http://work.example.com/login' => Http::response('', 301, ['Location' => 'https://parked.example.net/'])], 'https_redirect'],
    'TLS proxy not trusted' => [fn () => [DOCTOR_BASE.'/login' => Http::response('<html><script src="http://work.example.com/build/app.js"></script></html>', 200, goodHeaders())], 'proxy'],
]);

it('accepts a server that does not answer plain HTTP at all', function () {
    inProduction();
    workingScanner();
    fakeInstance(['http://work.example.com/login' => fn () => throw new ConnectionException('refused')]);

    expect(failing(app(Doctor::class)->run(DOCTOR_BASE)))->toBe([]);
});

it('warns when the database on another host is reached without TLS', function (array $connection, bool $ok) {
    inProduction();
    fakeInstance();
    // The open connection of the test stays as it is; only the settings change.
    config(['database.connections.'.config('database.default') => $connection]);

    expect(in_array('database_tls', failing(app(Doctor::class)->run(DOCTOR_BASE, false)), true))->toBe(! $ok);
})->with([
    'MySQL elsewhere without TLS' => [['driver' => 'mysql', 'host' => 'db.example.com', 'options' => []], false],
    'MySQL elsewhere with a CA' => [fn () => ['driver' => 'mysql', 'host' => 'db.example.com', 'options' => [Mysql::ATTR_SSL_CA => '/etc/ssl/certs/ca.pem']], true],
    'MariaDB elsewhere without TLS' => [['driver' => 'mariadb', 'host' => '10.0.0.5', 'options' => []], false],
    'MySQL on the same server' => [['driver' => 'mysql', 'host' => '127.0.0.1', 'options' => []], true],
    'MySQL over a socket' => [['driver' => 'mysql', 'host' => 'db.example.com', 'unix_socket' => '/run/mysqld/mysqld.sock', 'options' => []], true],
    'PostgreSQL elsewhere, TLS only preferred' => [['driver' => 'pgsql', 'host' => 'db.example.com', 'sslmode' => 'prefer'], false],
    'PostgreSQL elsewhere, TLS required' => [['driver' => 'pgsql', 'host' => 'db.example.com', 'sslmode' => 'verify-full'], true],
    'PostgreSQL elsewhere, TLS without certificate check' => [['driver' => 'pgsql', 'host' => 'db.example.com', 'sslmode' => 'require'], false],
    'PostgreSQL elsewhere, CA checked' => [['driver' => 'pgsql', 'host' => 'db.example.com', 'sslmode' => 'verify-ca'], true],
    'DB_URL to another host over a local default' => [['driver' => 'mysql', 'url' => 'mysql://user:secret@db.example.com:3306/app', 'host' => '127.0.0.1', 'options' => []], false],
    'DB_URL with sslmode require over verify-full' => [['driver' => 'pgsql', 'url' => 'pgsql://user:secret@db.example.com:5432/app?sslmode=require', 'host' => 'db.example.com', 'sslmode' => 'verify-full'], false],
    'SQLite' => [['driver' => 'sqlite', 'database' => ':memory:'], true],
]);

it('takes the database of the Docker stack as on the same server, never one behind DB_URL', function (array $connection, bool $ok) {
    // QA-26: the Docker stack reaches its database as "db" over an internal network that never leaves the host.
    inProduction();
    fakeInstance();
    config(['database.connections.'.config('database.default') => $connection, 'database.same_host' => true]);

    expect(in_array('database_tls', failing(app(Doctor::class)->run(DOCTOR_BASE, false)), true))->toBe(! $ok);
})->with([
    'MariaDB service of the stack' => [['driver' => 'mariadb', 'host' => 'db', 'options' => []], true],
    'DB_URL to another host' => [['driver' => 'mariadb', 'url' => 'mysql://user:secret@db.example.com:3306/app', 'host' => 'db', 'options' => []], false],
    // SEC-29: the setting vouches for a service name of the stack only, never for a host on the network.
    'host name of another server' => [['driver' => 'mariadb', 'host' => 'db.example.com', 'options' => []], false],
    'address of another server' => [['driver' => 'mariadb', 'host' => '10.0.0.5', 'options' => []], false],
]);

it('reads DB_SAME_HOST as a boolean, so "no" or "off" never switches the check off', function (string $value, bool $expected) {
    // SEC-30: a plain cast took every non-empty word for true.
    putenv("DB_SAME_HOST={$value}");
    $_ENV['DB_SAME_HOST'] = $_SERVER['DB_SAME_HOST'] = $value;

    try {
        $config = require base_path('config/database.php');
    } finally {
        putenv('DB_SAME_HOST');
        unset($_ENV['DB_SAME_HOST'], $_SERVER['DB_SAME_HOST']);
    }

    expect($config['same_host'])->toBe($expected);
})->with([
    'true' => ['true', true],
    'yes' => ['yes', true],
    'no' => ['no', false],
    'off' => ['off', false],
    '0' => ['0', false],
]);

it('does not take a database on another host as on the same server without the setting', function () {
    inProduction();
    fakeInstance();
    config(['database.connections.'.config('database.default') => ['driver' => 'mariadb', 'host' => 'db', 'options' => []]]);

    expect(failing(app(Doctor::class)->run(DOCTOR_BASE, false)))->toContain('database_tls');
});

// BL-036: a backup that stopped running is noticed, not found on the day it is needed.
it('warns when the daily backup is missing or not signed', function () {
    inProduction();
    fakeInstance();
    $storage = sys_get_temp_dir().'/doctor-'.bin2hex(random_bytes(6));
    mkdir($storage.'/framework', 0777, true);
    mkdir($storage.'/logs');
    mkdir($storage.'/backups');
    $this->app->useStoragePath($storage);
    $run = fn (): array => failing(app(Doctor::class)->run(DOCTOR_BASE, false));

    try {
        // Without a key there is no daily backup to miss.
        config(['backup.public_key' => '', 'backup.signing_key' => '']);
        expect($run())->not->toContain('backup')->not->toContain('backup_signature');

        config(['backup.public_key' => 'set', 'backup.signing_key' => 'set']);
        expect($run())->toContain('backup');
        file_put_contents($storage.'/backups/backup-20261201-023000.ptkbak', 'x');
        touch($storage.'/backups/backup-20261201-023000.ptkbak', now()->subHours(30)->getTimestamp());
        expect($run())->toContain('backup');
        file_put_contents($storage.'/backups/backup-20261208-023000.ptkbak', 'x');
        expect($run())->not->toContain('backup')->not->toContain('backup_signature');

        config(['backup.signing_key' => '']);
        expect($run())->toContain('backup_signature');
    } finally {
        File::deleteDirectory($storage);
    }
});

it('names tables without transactions, which a restore cannot take back', function () {
    inProduction();
    fakeInstance();
    DB::statement('CREATE TABLE doctor_myisam (id INT PRIMARY KEY) ENGINE=MyISAM');

    try {
        $finding = collect(app(Doctor::class)->run(DOCTOR_BASE, false))->firstWhere('check', 'transactions');
        expect($finding->ok)->toBeFalse()->and($finding->severity)->toBe(Finding::CRITICAL)->and($finding->detail)->toContain('doctor_myisam');
    } finally {
        DB::statement('DROP TABLE doctor_myisam');
    }
})->skip(fn (): bool => ! in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true), 'MySQL and MariaDB only');

it('warns when the session time zone of MySQL or MariaDB is not UTC, and says nothing elsewhere', function () {
    inProduction();
    fakeInstance();
    $zone = function (?string $zone): void {
        $this->app->instance(DatabaseTimeZone::class, new class($zone) extends DatabaseTimeZone
        {
            public function __construct(private readonly ?string $zone) {}

            public function current(): ?string
            {
                return $this->zone;
            }
        });
    };
    $finding = fn (): ?Finding => collect(app(Doctor::class)->run(DOCTOR_BASE, false))->firstWhere('check', 'db_time_zone');

    $zone(null);
    expect($finding())->toBeNull();
    foreach (['UTC', '+00:00', 'utc'] as $utc) {
        $zone($utc);
        expect($finding()->ok)->toBeTrue();
    }
    foreach (['+02:00', 'Europe/Sarajevo', 'CET'] as $other) {
        $zone($other);
        expect($finding())->ok->toBeFalse()->severity->toBe(Finding::WARNING)->detail->toBe($other);
    }
    expect(__('core:doctor.db_time_zone.fix', [], 'en'))->toContain('DB_TIMEZONE=+00:00')->toContain('docs/admin/server.md');
});

it('warns when the server writes amounts of every language the English way', function () {
    inProduction();
    fakeInstance();
    $finding = fn (): ?Finding => collect(app(Doctor::class)->run(DOCTOR_BASE, false))->firstWhere('check', 'language_data');
    // The tests run where the languages are complete, as the image must be.
    expect($finding()?->ok)->toBeTrue();

    $this->app->instance(LanguageData::class, new class extends LanguageData
    {
        public function complete(): bool
        {
            return false;
        }
    });
    expect($finding())->ok->toBeFalse()->severity->toBe(Finding::WARNING);
    expect(__('core:doctor.language_data.fix', [], 'en'))->toContain('icu-data-full')
        ->and((string) file_get_contents(base_path('deploy/docker/Dockerfile')))->toContain('icu-data-full');
});

it('reads the session time zone of the database only where it can differ from UTC', function () {
    $zone = app(DatabaseTimeZone::class)->current();

    if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
        expect($zone)->toBeString();
        DB::statement("SET time_zone = '+02:00'");
        expect(app(DatabaseTimeZone::class)->current())->toBe('+02:00');
        DB::statement("SET time_zone = '+00:00'");
        expect(DatabaseTimeZone::isUtc((string) app(DatabaseTimeZone::class)->current()))->toBeTrue();
    } else {
        expect($zone)->toBeNull();
    }
    expect(DatabaseTimeZone::isUtc('SYSTEM'))->toBeFalse()->and(DatabaseTimeZone::isUtc(' utc '))->toBeTrue();
});

it('warns when the newest log file cannot be written', function () {
    inProduction();
    fakeInstance();
    $storage = sys_get_temp_dir().'/doctor-'.bin2hex(random_bytes(6));
    mkdir($storage.'/framework', 0777, true);
    mkdir($storage.'/logs');
    $this->app->useStoragePath($storage);
    file_put_contents($storage.'/logs/laravel.log', 'synthetic');

    try {
        expect(failing(app(Doctor::class)->run(DOCTOR_BASE, false)))->not->toContain('storage');
        chmod($storage.'/logs/laravel.log', 0444);
        expect(failing(app(Doctor::class)->run(DOCTOR_BASE, false)))->toContain('storage');
    } finally {
        chmod($storage.'/logs/laravel.log', 0644);
        File::deleteDirectory($storage);
    }
});

it('flags debug output and a development environment on a public server only', function () {
    fakeInstance();
    config(['app.debug' => true]);
    app()->detectEnvironment(fn (): string => 'local');

    expect(failing(app(Doctor::class)->run(DOCTOR_BASE)))->toContain('debug', 'environment')
        ->and(failing(app(Doctor::class)->run('http://work.example.test')))->not->toContain('debug', 'environment', 'https');
});

it('accepts a refused health check only when the operator restricted it', function () {
    inProduction();
    fakeInstance([DOCTOR_BASE.'/health' => Http::response('Not Found', 404)]);
    config(['health.allowed_ips' => '10.0.0.0/8']);

    expect(failing(app(Doctor::class)->run(DOCTOR_BASE)))->not->toContain('health');
});

it('checks the address of the operator tenant, not APP_URL', function () {
    Http::fake(['*' => Http::response('', 404)]);

    app(Doctor::class)->run();

    Http::assertSent(fn (Request $request): bool => parse_url($request->url(), PHP_URL_HOST) === 'localhost'
        && parse_url($request->url(), PHP_URL_PATH) === '/login');
});

it('exits non-zero on critical findings so monitoring can alert', function () {
    fakeInstance([DOCTOR_BASE.'/.env' => Http::response('APP_KEY=x', 200)]);

    $this->artisan('projektrack:doctor', ['--external' => DOCTOR_BASE])->assertFailed();
});

it('logs new critical problems once and keeps the report on a check of another address', function () {
    Log::spy();
    fakeInstance([DOCTOR_BASE.'/.env' => Http::response('APP_KEY=x', 200)]);

    app(Doctor::class)->run(DOCTOR_BASE);
    app(Doctor::class)->run(DOCTOR_BASE);
    Log::shouldHaveReceived('critical')->once();

    $before = app(Doctor::class)->last();
    $this->artisan('projektrack:doctor', ['--external' => 'https://other.example.com']);
    expect(app(Doctor::class)->last())->toEqual($before);
});

it('shows the last report and a banner to administrators of the operator tenant', function () {
    inProduction();
    fakeInstance([DOCTOR_BASE.'/.env' => Http::response('APP_KEY=x', 200)]);
    app(Doctor::class)->run(DOCTOR_BASE);
    app()->detectEnvironment(fn (): string => 'testing');
    $admin = doctorAdmin();

    $this->actingAs($admin)->get('/admin/doctor')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('admin/Doctor')
            ->where('findings', fn ($findings) => collect($findings)->contains(fn ($f) => $f['check'] === 'web_root' && $f['ok'] === false && $f['detail'] === '/.env' && $f['fix'] === __('core:doctor.web_root.fix', [], 'en')))
            ->where('doctorAlerts', 1));

    // Other users see neither the page nor the banner.
    $this->actingAs(User::factory()->create())->get('/dashboard')
        ->assertInertia(fn (AssertableInertia $page) => $page->where('doctorAlerts', null));
    $this->actingAs(User::factory()->create())->get('/admin/doctor')->assertForbidden();
});

it('hides the installation report from administrators of customer tenants', function () {
    fakeInstance([DOCTOR_BASE.'/.env' => Http::response('APP_KEY=x', 200)]);
    app(Doctor::class)->run(DOCTOR_BASE);
    $admin = doctorAdmin();
    $operator = Tenant::factory()->create();

    // Several tenants and none named: nobody sees it.
    $this->actingAs($admin)->get('/admin/doctor')->assertNotFound();
    $this->actingAs($admin)->post('/admin/doctor')->assertNotFound();
    $this->actingAs($admin)->get('/dashboard')
        ->assertInertia(fn (AssertableInertia $page) => $page->where('doctorAlerts', null));

    // Another tenant is the operator: still nothing for this one.
    config(['doctor.operator_tenant' => $operator->slug]);
    $this->actingAs($admin)->get('/admin/doctor')->assertNotFound();

    config(['doctor.operator_tenant' => $this->tenant->slug]);
    $this->actingAs($admin)->get('/admin/doctor')->assertOk();
});

it('asks the scheduler for a check, for operator administrators only', function () {
    $this->actingAs(doctorAdmin())->post('/admin/doctor')->assertRedirect();
    expect(Cache::get(Doctor::REQUESTED_KEY))->toBeTrue();

    Cache::forget(Doctor::REQUESTED_KEY);
    $this->actingAs(User::factory()->create())->post('/admin/doctor')->assertForbidden();
    expect(Cache::has(Doctor::REQUESTED_KEY))->toBeFalse();
});

it('runs a requested check once, and only when one was requested', function () {
    fakeInstance();

    $this->artisan('projektrack:doctor', ['--requested' => true])->assertSuccessful();
    expect(app(Doctor::class)->last())->toBeNull();

    Cache::put(Doctor::REQUESTED_KEY, true);
    $this->artisan('projektrack:doctor', ['--requested' => true]);
    expect(app(Doctor::class)->last())->not->toBeNull()
        ->and(Cache::has(Doctor::REQUESTED_KEY))->toBeFalse();
});

// BL-071: mails of the first invitation and invoice must leave the server.
it('warns when mails go nowhere or the queue stands still', function () {
    inProduction();
    fakeInstance();
    $run = fn (): array => failing(app(Doctor::class)->run(DOCTOR_BASE, false));

    config(['mail.default' => 'log']);
    expect($run())->toContain('mail');
    config(['mail.default' => 'smtp']);
    expect($run())->not->toContain('mail');

    config(['queue.default' => 'database']);
    DB::table('jobs')->insert(['queue' => 'default', 'payload' => '{}', 'attempts' => 0, 'available_at' => now()->subMinutes(20)->getTimestamp(), 'created_at' => now()->subMinutes(20)->getTimestamp()]);
    expect($run())->toContain('queue');
    DB::table('jobs')->delete();
    expect($run())->not->toContain('queue');
    DB::table('failed_jobs')->insert(['uuid' => (string) Str::uuid(), 'connection' => 'database', 'queue' => 'default', 'payload' => '{}', 'exception' => 'x', 'failed_at' => now()]);
    expect($run())->toContain('queue');
    DB::table('failed_jobs')->update(['failed_at' => now()->subDays(2)]);
    expect($run())->not->toContain('queue');
});

it('warns before the cache is full, because a full one refuses to write (S-1949)', function () {
    fakeInstance();
    $check = fn (): ?Finding => collect(app(Doctor::class)->run(DOCTOR_BASE, false))->firstWhere('check', 'cache_memory');
    expect($check())->toBeNull();
    config(['queue.default' => 'redis']);
    // Stands for the server; without a limit named it does not answer.
    $says = fn (int $used, ?int $most) => Redis::swap(new class($used, $most)
    {
        public function __construct(private int $used, private ?int $most) {}

        public function connection(): self
        {
            return $this;
        }

        /** @return array<string, int|string> */
        public function command(string $name, array $about): array
        {
            return $this->most === null || [$name, $about] !== ['info', ['memory']] ? throw new RuntimeException('no answer') : ['used_memory' => $this->used << 20, 'maxmemory' => (string) ($this->most << 20)];
        }
    });
    $says(204, 256);
    expect($check())->ok->toBeTrue()->detail->toBe('204 / 256 MB');
    $says(205, 256);
    expect($check())->ok->toBeFalse()->severity->toBe(Finding::WARNING)->and(__($check()?->fix() ?? '', [], 'en'))->toContain('REDIS_MAXMEMORY');
    // A server of the operator without a limit, and one that does not answer.
    foreach ([0, null] as $most) {
        $says(900, $most);
        expect($check())->toBeNull();
    }
});

it('sends a test mail to the administrator, for operator administrators only', function () {
    Notification::fake();
    $admin = doctorAdmin();
    $this->actingAs($admin)->post('/admin/doctor/mail')->assertRedirect()->assertSessionHasNoErrors();
    Notification::assertSentTo($admin, TestMail::class);
    expect(AuditEntry::query()->where('action', 'doctor.test_mail')->sole()->contextData())->toBe(['sent' => true]);

    $this->actingAs(User::factory()->create())->post('/admin/doctor/mail')->assertForbidden();
    Notification::assertSentTimes(TestMail::class, 1);
});

// BL-010: with a virus scanner configured, it must answer and must find the EICAR test string.
it('checks the virus scanner only when one is configured, with PING and the EICAR string', function () {
    inProduction();
    fakeInstance();
    $run = fn (): array => failing(app(Doctor::class)->run(DOCTOR_BASE, false));
    $scannerAnswering = function (string ...$replies): MalwareScan {
        $peers = [];

        return new MalwareScan('unix:///fake', 5, function () use (&$replies, &$peers) {
            [$ours, $theirs] = stream_socket_pair(PHP_OS_FAMILY === 'Windows' ? STREAM_PF_INET : STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
            fwrite($theirs, (string) array_shift($replies));
            stream_socket_shutdown($theirs, STREAM_SHUT_WR);
            $GLOBALS['clamdPeers'][] = $theirs;

            return $ours;
        });
    };

    expect($run())->not->toContain('virus_scan');

    config(['uploads.clamd' => 'unix:///fake']);
    app()->instance(MalwareScan::class, $scannerAnswering("PONG\0", "stream: Win.Test.EICAR_HDB-1 FOUND\0"));
    expect($run())->not->toContain('virus_scan');

    app()->instance(MalwareScan::class, $scannerAnswering(''));
    expect($run())->toContain('virus_scan');

    app()->instance(MalwareScan::class, $scannerAnswering("PONG\0", "stream: OK\0"));
    expect($run())->toContain('virus_scan');
});

// VS-02: without a scanner every upload is stored unchecked, and the check says so.
it('warns while no virus scanner is set', function () {
    inProduction();
    fakeInstance();
    $off = fn (): ?Finding => collect(app(Doctor::class)->run(DOCTOR_BASE, false))->firstWhere('check', 'virus_scan_off');

    config(['uploads.clamd' => '']);
    app()->forgetInstance(MalwareScan::class);
    $found = $off();
    expect($found)->toBeInstanceOf(Finding::class)->and($found->ok)->toBeFalse()->and($found->severity)->toBe(Finding::WARNING)
        ->and(__($found->title()))->not->toBe($found->title())->and(__($found->fix()))->not->toBe($found->fix());

    config(['uploads.clamd' => 'unix:///fake']);
    app()->forgetInstance(MalwareScan::class);
    expect($off()?->ok ?? true)->toBeTrue();
});

// BL-010 review: a file the scanner could not judge stays downloadable and is never scanned again, so the check says how many there are.
it('warns with the number of files that stay unscanned, in all companies, and only when there are some', function () {
    inProduction();
    fakeInstance();
    $run = fn (): array => app(Doctor::class)->run(DOCTOR_BASE, false);
    $file = fn (string $status, ?Tenant $tenant = null) => DB::table('files')->insert([
        'id' => (string) Str::ulid(), 'tenant_id' => ($tenant ?? $this->tenant)->id, 'disk' => 'local', 'storage_key' => 'k/'.Str::random(8), 'original_name' => 'a.pdf', 'mime_type' => 'application/pdf',
        'size_bytes' => 1, 'sha256' => str_repeat('a', 64), 'scan_status' => $status, 'context' => 'attachments', 'created_at' => now(), 'updated_at' => now(),
    ]);

    expect(failing($run()))->not->toContain('unscanned_files');

    $file('clean');
    $file('unscanned');
    $file('unscanned', Tenant::factory()->create());
    $found = collect($run())->firstWhere('check', 'unscanned_files');

    expect($found)->toBeInstanceOf(Finding::class)->and($found->ok)->toBeFalse()->and($found->severity)->toBe(Finding::WARNING)->and($found->detail)->toBe('2')
        ->and(__($found->title()))->not->toBe($found->title())->and(__($found->fix()))->not->toBe($found->fix());
});

// BL-118 review: a source that throws must not end the run; it is one critical finding of its own.
it('turns a finding source that throws into one critical finding and still runs the others', function () {
    inProduction();
    fakeInstance();
    $broken = new class implements FindingSource
    {
        public function findings(): array
        {
            throw new RuntimeException('Secret detail of the failure');
        }
    };
    $fine = new class implements FindingSource
    {
        public function findings(): array
        {
            return [new Finding('other_source', Finding::WARNING, false, 'still here')];
        }
    };
    app()->instance('test.broken_source', $broken);
    app()->instance('test.fine_source', $fine);
    app()->tag(['test.broken_source', 'test.fine_source'], FindingSource::TAG);

    $findings = app(Doctor::class)->run(DOCTOR_BASE, false);
    $source = array_values(array_filter($findings, fn (Finding $f): bool => $f->check === 'finding_source'));

    expect($source)->toHaveCount(1)->and($source[0]->ok)->toBeFalse()->and($source[0]->severity)->toBe(Finding::CRITICAL)
        ->and($source[0]->detail)->toContain('RuntimeException')->not->toContain('Secret')
        ->and(failing($findings))->toContain('other_source');
    foreach (['en', 'bs', 'de'] as $locale) {
        expect(__('core:doctor.finding_source.title', [], $locale))->not->toBe('core:doctor.finding_source.title')
            ->and(__('core:doctor.finding_source.fix', [], $locale))->not->toBe('core:doctor.finding_source.fix');
    }
});

it('warns while sign-ins come from the address of the gateway, and only who runs the server learns it (S-1950)', function () {
    workingScanner();
    fakeInstance();
    config(['projektrack.proxy_networks' => '172.31.240.0/24', 'trustedproxy.proxies' => '172.31.240.10']);
    $admin = doctorAdmin();
    $from = function (string $visitor) use ($admin): void {
        $this->withServerVariables(['REMOTE_ADDR' => '172.31.240.10', 'HTTP_X_FORWARDED_FOR' => $visitor])->post(route('login.store'), ['email' => $admin->email, 'password' => 'wrong']);
        HttpRequest::setTrustedProxies([], HttpRequest::HEADER_X_FORWARDED_FOR);
    };
    $check = fn (): Finding => collect(app(Doctor::class)->run(DOCTOR_BASE))->firstOrFail('check', 'visitor_addresses');
    $from('2001:db8::25');
    expect(AuditEntry::query()->where('action', 'auth.login_failed')->sole()->ip_address)->toBe('2001:db8::25')
        ->and($check()->ok)->toBeTrue();
    $from('172.31.240.1');
    expect($check())->ok->toBeFalse()->severity->toBe(Finding::WARNING)->detail->toBe('172.31.240.1')
        ->and(__($check()->fix()))->toContain('docs/admin/bs/docker.md');

    $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1'])->actingAs($admin)->get('/admin/doctor')->assertOk()->assertSee('172.31.240.1');
    $amra = User::factory()->withTwoFactor()->create();
    app(RoleManager::class)->assign($amra, Role::query()->where('key', 'employee')->firstOrFail());
    app()->forgetScopedInstances();
    $this->actingAs($amra)->get('/admin/doctor')->assertForbidden()->assertDontSee('172.31.240.1');
    // The day after it is gone, once the server hands on the real addresses.
    $this->travel(25)->hours();
    expect($check()->ok)->toBeTrue();
});
