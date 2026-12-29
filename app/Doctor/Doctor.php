<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Doctor;

use App\Auth\AllowedNetworks;
use App\Files\MalwareScan;
use App\Http\Middleware\SetSecurityHeaders;
use App\Models\AuditEntry;
use App\Models\Setting;
use App\Models\StoredFile;
use App\Models\Tenant;
use App\Tenancy\SignUps;
use App\Tenancy\TenantResolver;
use App\Tenancy\TenantUrls;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Response;
use Illuminate\Support\ConfigurationUrlParser;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Pdo\Mysql;
use Throwable;

/**
 * `projektrack doctor` (S-0988, security baseline 6.3): checks a live
 * installation from outside, as a visitor would see it, plus the settings
 * that must hold on a public server. The last report is kept for the admin
 * page.
 */
final class Doctor
{
    public const string CACHE_KEY = 'doctor.report';

    /** Set by "Check now"; the scheduler runs the check within a minute. */
    public const string REQUESTED_KEY = 'doctor.requested';

    /** What must never answer 200 from the web root. */
    public const array PRIVATE_PATHS = [
        '/.env',
        '/.git/HEAD',
        '/.git/config',
        '/composer.json',
        '/artisan',
        '/storage/logs/laravel.log',
        '/vendor/autoload.php',
        '/database/database.sqlite',
    ];

    /** Words and patterns no anonymous response may contain (INV-09). */
    public const array FINGERPRINTS = ['/Projektrack/i', '/PROJEKTRA/', '/Laravel/i', '/Symfony/i', '/\bVite\b/', '/\bInertia\b/', '/\bPHP\/\d/', '/X-Debug/i'];

    public function __construct(
        private readonly Factory $http,
        private readonly Repository $cache,
        private readonly DoctorAccess $access,
        private readonly TenantUrls $urls,
    ) {}

    /**
     * Checks $base, or the primary host of the operator tenant (APP_URL is
     * usually not a tenant host, so its sign-in page would be a bare 404).
     * Without $store the admin page keeps its report (a check of another URL).
     *
     * @return list<Finding>
     */
    public function run(?string $base = null, bool $store = true): array
    {
        $base = rtrim($base ?? $this->defaultBase(), '/');
        $local = $this->isLocal($base);
        $findings = [
            new Finding('debug', Finding::CRITICAL, config('app.debug') !== true || $local),
            new Finding('environment', Finding::WARNING, app()->environment('production') || $local),
            new Finding('app_key', Finding::CRITICAL, is_string(config('app.key')) && config('app.key') !== ''),
            new Finding('https', Finding::WARNING, str_starts_with($base, 'https://') || $local),
            new Finding('storage', Finding::CRITICAL, is_writable(storage_path('framework')) && is_writable(storage_path('logs')) && $this->logWritable()),
            $this->databaseTls(),
            ...$this->backup(),
        ];
        $transactions = $this->transactions();
        if ($transactions !== null) {
            $findings[] = $transactions;
        }
        // Stored times assume UTC: a session in another zone shifts what TIMESTAMP columns return (MySQL and MariaDB only).
        $zone = app(DatabaseTimeZone::class)->current();
        if ($zone !== null) {
            $findings[] = new Finding('db_time_zone', Finding::WARNING, DatabaseTimeZone::isUtc($zone), $zone);
        }
        // Amounts, dates and names of languages on documents come from the language data of the server.
        $findings[] = new Finding('language_data', Finding::WARNING, app(LanguageData::class)->complete());
        // Invitations, invoices and resets need mail that leaves the server (BL-071).
        $findings[] = new Finding('mail', Finding::WARNING, ! in_array(config('mail.default'), ['log', 'array'], true) || $local);
        // Companies open workspaces themselves (S-1776): they have to accept the terms and the data processing agreement.
        if (config()->string('projektrack.sign_up.domain', '') !== '') {
            $findings[] = new Finding('sign_up_texts', Finding::WARNING, count(SignUps::texts()) === 2);
            $findings[] = new Finding('sign_up_full', Finding::WARNING, ! SignUps::full());
            // There the sign-up answers instead of the workspace.
            $findings[] = new Finding('sign_up_host', Finding::WARNING, app(TenantResolver::class)->forHost(config()->string('projektrack.sign_up.domain')) === null);
        }
        $queue = $this->queue();
        if ($queue !== null) {
            $findings[] = $queue;
        }
        $memory = $this->cacheMemory();
        if ($memory !== null) {
            $findings[] = $memory;
        }
        $scanner = app(MalwareScan::class);
        if ($scanner->enabled()) {
            $failed = $scanner->probe();
            $findings[] = new Finding('virus_scan', Finding::WARNING, $failed === null, $failed);
        } else {
            // Uploads are stored without a scan; the operator has to know (VS-02).
            $findings[] = new Finding('virus_scan_off', Finding::WARNING, false);
        }
        // Files the scanner could not judge stay downloadable and are not scanned again: the number, over all companies, nothing else (the check runs outside a company).
        $unscanned = StoredFile::query()->withoutGlobalScopes()->where('scan_status', 'unscanned')->count();
        if ($unscanned > 0) {
            $findings[] = new Finding('unscanned_files', Finding::WARNING, false, (string) $unscanned);
        }

        if (AllowedNetworks::switchedOff()) {
            $findings[] = new Finding('sign_in_networks_off', Finding::WARNING, false);
        }
        // A list saved before the proxies were set like this keeps nobody out.
        if (AllowedNetworks::believesAnybody() && Setting::query()->withoutGlobalScopes()->where('key', AllowedNetworks::KEY)->get(['id', 'value'])->contains(fn (Setting $list): bool => $list->value !== [])) {
            $findings[] = new Finding('sign_in_networks_proxy', Finding::WARNING, false);
        }
        // Visitors who arrive with the address of the gateway cannot be told apart (S-1950).
        if (config()->string('projektrack.proxy_networks') !== '') {
            $gateway = AuditEntry::query()->withoutGlobalScopes()->whereIn('tenant_id', Tenant::query()->select('id'))->whereIn('action', ['auth.login', 'auth.login_failed'])
                ->where('occurred_at', '>=', now()->subDay())->whereNotNull('ip_address')->distinct()->get(['ip_address'])->first(fn (AuditEntry $entry): bool => AllowedNetworks::between((string) $entry->ip_address))?->ip_address;
            $findings[] = new Finding('visitor_addresses', Finding::WARNING, $gateway === null, $gateway);
        }

        $page = $this->get($base.'/login');
        if ($page === null || ! $page->successful()) {
            $findings[] = new Finding('reachable', Finding::CRITICAL, false, $page === null ? '/login' : "/login {$page->status()}");
        } else {
            $findings[] = new Finding('reachable', Finding::CRITICAL, true);
            array_push($findings, ...$this->headers('page', $page, $base));
            $findings[] = $this->noFingerprint('page', $page);
            if (str_starts_with($base, 'https://')) {
                $findings[] = $this->proxy($page, $base);
            }
        }

        if (str_starts_with($base, 'https://')) {
            $findings[] = $this->httpsRedirect($base);
        }

        $asset = $this->assetPath();
        $assetResponse = $asset !== null ? $this->get($base.$asset) : null;
        if ($assetResponse !== null) {
            $findings[] = new Finding('asset_headers', Finding::WARNING, $this->robotsHeaderOk($assetResponse), $asset);
        }

        $findings[] = $this->robots($base);
        $missing = $this->get($base.'/'.Str::lower(Str::random(16)));
        $findings[] = $this->notFound($missing);
        if ($missing !== null) {
            $findings[] = $this->noFingerprint('not_found', $missing);
        }
        $findings[] = $this->privatePaths($base);
        $findings[] = $this->health($base);
        // Checks of modules, from their own nightly runs (BL-031).
        foreach (app()->tagged(FindingSource::TAG) as $source) {
            if ($source instanceof FindingSource) {
                // One source that fails must not end the run: it is one critical finding, named by class and type, never by message.
                try {
                    array_push($findings, ...$source->findings());
                } catch (Throwable $e) {
                    Log::error('Doctor: a finding source failed.', ['source' => $source::class, 'exception' => $e]);
                    $findings[] = new Finding('finding_source', Finding::CRITICAL, false, class_basename($source).': '.class_basename($e));
                }
            }
        }

        if ($store) {
            $this->store($base, $findings);
        }

        return $findings;
    }

    /**
     * The last report, or null before the first run.
     *
     * @return array{at: string, base: string, findings: list<Finding>}|null
     */
    public function last(): ?array
    {
        $report = $this->cache->get(self::CACHE_KEY);

        if (! is_array($report) || ! is_array($report['findings'] ?? null)) {
            return null;
        }

        $findings = [];
        foreach ($report['findings'] as $item) {
            if (is_array($item) && is_string($item['check'] ?? null) && is_string($item['severity'] ?? null) && is_bool($item['ok'] ?? null)) {
                $detail = $item['detail'] ?? null;
                $findings[] = new Finding($item['check'], $item['severity'], $item['ok'], is_string($detail) ? $detail : null);
            }
        }

        return [
            'at' => is_string($report['at'] ?? null) ? $report['at'] : '',
            'base' => is_string($report['base'] ?? null) ? $report['base'] : '',
            'findings' => $findings,
        ];
    }

    /** Critical findings of the last report, for the admin banner. */
    public function criticalProblems(): int
    {
        $last = $this->last();

        return $last === null ? 0 : count($this->critical($last['findings']));
    }

    /**
     * @param  list<Finding>  $findings
     * @return list<string>
     */
    private function critical(array $findings): array
    {
        return array_values(array_map(
            fn (Finding $f): string => $f->check,
            array_filter($findings, fn (Finding $f): bool => ! $f->ok && $f->severity === Finding::CRITICAL),
        ));
    }

    /** @param list<Finding> $findings */
    private function store(string $base, array $findings): void
    {
        $before = $this->criticalProblems();
        $critical = $this->critical($findings);

        $this->cache->forever(self::CACHE_KEY, [
            'at' => now()->toIso8601String(),
            'base' => $base,
            'findings' => array_map(fn (Finding $f): array => $f->toArray(), $findings),
        ]);

        // New critical problems reach the log, where monitoring picks them up.
        if ($before === 0 && $critical !== []) {
            Log::critical('System check found critical problems.', ['checks' => $critical]);
        }
    }

    /** The address of the operator, or the one from the settings. */
    public function defaultBase(): string
    {
        $operator = $this->access->operatorTenant();

        // A shared installation must name its operator, else nobody sees the report.
        if ($operator === null && Tenant::query()->count() > 1) {
            Log::warning('System check: several tenants and no DOCTOR_OPERATOR_TENANT; the report is shown to nobody.');
        }

        return ($operator !== null ? $this->urls->root($operator) : null) ?? config()->string('app.url');
    }

    /** A development address, where debug output and plain HTTP are expected. */
    private function isLocal(string $base): bool
    {
        $host = strtolower(trim((string) parse_url($base, PHP_URL_HOST), '[]'));

        return in_array($host, ['localhost', '127.0.0.1', '::1'], true)
            || str_ends_with($host, '.localhost')
            || str_ends_with($host, '.test');
    }

    /** @return list<Finding> */
    private function headers(string $what, Response $response, string $base): array
    {
        $server = (string) $response->header('Server');

        return [
            new Finding('robots_header', Finding::CRITICAL, $this->robotsHeaderOk($response), $what),
            new Finding('referrer_policy', Finding::CRITICAL, $response->header('Referrer-Policy') === 'no-referrer', $what),
            new Finding('powered_by', Finding::WARNING, $response->header('X-Powered-By') === '', $what),
            new Finding('server_signature', Finding::WARNING, preg_match('/\d/', $server) !== 1, $what),
            new Finding('csp', Finding::CRITICAL, str_contains((string) $response->header('Content-Security-Policy'), "frame-ancestors 'none'"), $what),
            new Finding('hsts', Finding::WARNING, ! str_starts_with($base, 'https://') || str_contains((string) $response->header('Strict-Transport-Security'), 'max-age='), $what),
        ];
    }

    private function robotsHeaderOk(Response $response): bool
    {
        $header = (string) $response->header('X-Robots-Tag');
        $wanted = array_map('trim', explode(',', SetSecurityHeaders::ROBOTS));

        return array_diff($wanted, array_map('trim', explode(',', $header))) === [];
    }

    private function noFingerprint(string $what, Response $response): Finding
    {
        $body = $response->body();

        foreach (self::FINGERPRINTS as $pattern) {
            if (preg_match($pattern, $body) === 1) {
                return new Finding('fingerprint', Finding::WARNING, false, $what);
            }
        }

        return new Finding('fingerprint', Finding::WARNING, true, $what);
    }

    private function robots(string $base): Finding
    {
        $response = $this->get($base.'/robots.txt');
        $body = $response !== null ? str_replace("\r\n", "\n", trim($response->body())) : null;

        return new Finding('robots_txt', Finding::CRITICAL, $body === "User-agent: *\nDisallow: /");
    }

    private function notFound(?Response $response): Finding
    {
        $leaks = $response === null
            || $response->status() !== 404
            || str_contains($response->body(), base_path())
            || preg_match('/(Stack trace|#0 |\.php:\d+)/', $response->body()) === 1;

        return new Finding('error_pages', Finding::CRITICAL, ! $leaks);
    }

    private function privatePaths(string $base): Finding
    {
        foreach (self::PRIVATE_PATHS as $path) {
            $response = $this->get($base.$path);

            if ($response !== null && $response->status() === 200) {
                return new Finding('web_root', Finding::CRITICAL, false, $path);
            }
        }

        return new Finding('web_root', Finding::CRITICAL, true);
    }

    private function health(string $base): Finding
    {
        $response = $this->get($base.'/health');
        // A 404 only counts when HEALTH_ALLOWED_IPS keeps the doctor out.
        $allowed = config('health.allowed_ips');
        $restricted = is_string($allowed) && trim($allowed) !== '';

        return new Finding('health', Finding::WARNING, $response !== null && ($response->body() === 'OK' || ($restricted && $response->status() === 404)));
    }

    /** Plain HTTP goes to HTTPS; a closed port 80 serves nothing and is fine. */
    private function httpsRedirect(string $base): Finding
    {
        $host = strtolower((string) parse_url($base, PHP_URL_HOST));
        $response = $this->get('http://'.$host.'/login');
        // Only to the same host: a redirect elsewhere is not this installation over HTTPS.
        $location = $response !== null ? (string) $response->header('Location') : '';
        $ok = $response === null
            || (in_array($response->status(), [301, 302, 307, 308], true)
                && str_starts_with(strtolower($location), 'https://')
                && strtolower((string) parse_url($location, PHP_URL_HOST)) === $host);

        return new Finding('https_redirect', Finding::WARNING, $ok, $response === null ? null : (string) $response->status());
    }

    /**
     * Behind a TLS proxy that is not in TRUSTED_PROXIES the application takes
     * the connection for plain HTTP and builds http:// links into its pages.
     */
    private function proxy(Response $page, string $base): Finding
    {
        return new Finding('proxy', Finding::WARNING, stripos($page->body(), 'http://'.parse_url($base, PHP_URL_HOST)) === false);
    }

    /**
     * The newest log file stays writable for this process, also when web
     * server and cron run as different users (LOG_PERMISSION).
     */
    private function logWritable(): bool
    {
        $files = glob(storage_path('logs').'/*.log') ?: [];
        usort($files, fn (string $a, string $b): int => (int) filemtime($b) <=> (int) filemtime($a));

        return $files === [] || is_writable($files[0]);
    }

    /** A database on another host is reached over TLS only. */
    private function databaseTls(): Finding
    {
        $connection = config('database.connections.'.config()->string('database.default'));
        $url = is_array($connection) ? ($connection['url'] ?? null) : null;
        // DB_URL overrides host and sslmode, as it does for the connection itself.
        $connection = is_array($connection) ? (new ConfigurationUrlParser)->parseConfiguration(array_filter($connection, is_string(...), ARRAY_FILTER_USE_KEY)) : null;
        $driver = is_array($connection) ? ($connection['driver'] ?? null) : null;
        if (! is_array($connection) || ! in_array($driver, ['mysql', 'mariadb', 'pgsql'], true)) {
            return new Finding('database_tls', Finding::WARNING, true);
        }

        $host = strtolower(trim(is_string($connection['host'] ?? null) ? $connection['host'] : '', '[]'));
        $socket = $connection['unix_socket'] ?? '';
        // The Docker stack says so (DB_SAME_HOST): its database service sits on an internal
        // network that never leaves the host. A DB_URL may point elsewhere, so it does not count (QA-26).
        // It vouches for a service name of the stack only, never for a host name or an address (SEC-29).
        $sameHost = config('database.same_host') === true && ($url === null || $url === '')
            && preg_match('/^[a-z0-9]([a-z0-9_-]*[a-z0-9])?$/', $host) === 1 && filter_var($host, FILTER_VALIDATE_IP) === false;
        if ($sameHost || in_array($host, ['', 'localhost', '127.0.0.1', '::1'], true) || (is_string($socket) && $socket !== '')) {
            return new Finding('database_tls', Finding::WARNING, true);
        }

        if ($driver === 'pgsql') {
            // "require" encrypts but takes any certificate.
            $tls = in_array($connection['sslmode'] ?? null, ['verify-ca', 'verify-full'], true);
        } else {
            $options = $connection['options'] ?? [];
            $ca = extension_loaded('pdo_mysql') && is_array($options) ? ($options[Mysql::ATTR_SSL_CA] ?? null) : null;
            $tls = is_string($ca) && $ca !== '';
        }

        return new Finding('database_tls', Finding::WARNING, $tls, $driver);
    }

    /**
     * With a backup key the daily backup runs at 02:30: the newest one is
     * younger than a day and a bit, and it is signed (BL-036).
     *
     * @return list<Finding>
     */
    private function backup(): array
    {
        if (! is_string(config('backup.public_key')) || config('backup.public_key') === '') {
            return [new Finding('backup', Finding::WARNING, true)];
        }
        $newest = 0;
        foreach (glob(storage_path('backups').'/backup-*.ptkbak') ?: [] as $file) {
            $newest = max($newest, (int) filemtime($file));
        }
        $signing = config('backup.signing_key');

        return [
            new Finding('backup', Finding::WARNING, $newest >= now()->subHours(26)->getTimestamp(), $newest === 0 ? null : date('c', $newest)),
            new Finding('backup_signature', Finding::WARNING, is_string($signing) && $signing !== ''),
        ];
    }

    /**
     * The database queue, worked by the scheduler every minute: a job waiting
     * longer than 15 minutes means the cron entry does not run; a job failed
     * in the last day is a mail or delivery that did not go out (BL-071).
     * Other queues are watched by their own tools.
     */
    private function queue(): ?Finding
    {
        if (config('queue.default') !== 'database') {
            return null;
        }
        try {
            $waiting = DB::table('jobs')->where('available_at', '<', now()->subMinutes(15)->getTimestamp())->count();
            $failed = DB::table('failed_jobs')->where('failed_at', '>', now()->subDay())->count();
        } catch (Throwable) {
            return new Finding('queue', Finding::WARNING, false);
        }

        return new Finding('queue', Finding::WARNING, $waiting === 0 && $failed === 0, $waiting + $failed === 0 ? null : "waiting {$waiting}, failed {$failed}");
    }

    /**
     * The cache of the Docker stack has a limit and refuses to write when it is full, so that no lock of the sign-in and
     * no job is dropped (S-1949). Nothing to say without a limit or without an answer.
     */
    private function cacheMemory(): ?Finding
    {
        if (! in_array('redis', [config('cache.default'), config('queue.default')], true)) {
            return null;
        }
        try {
            $info = Redis::connection()->command('info', ['memory']);
        } catch (Throwable) {
            return null;
        }
        [$used, $most] = array_map(fn (string $key): int => is_array($info) && is_numeric($info[$key] ?? null) ? (int) $info[$key] : 0, ['used_memory', 'maxmemory']);
        if ($most === 0) {
            return null;
        }

        return new Finding('cache_memory', Finding::WARNING, $used * 5 < $most * 4, intdiv($used, 1 << 20).' / '.intdiv($most, 1 << 20).' MB');
    }

    /**
     * MyISAM and other engines without transactions: a failed restore or
     * update cannot be taken back there. Only MySQL and MariaDB have them.
     */
    public function transactions(): ?Finding
    {
        $connection = DB::connection();
        if (! in_array($connection->getDriverName(), ['mysql', 'mariadb'], true)) {
            return null;
        }
        try {
            // The schema builder's own query: a hand-written one on information_schema
            // runs into the column names and collations of MySQL 8.
            $tables = [];
            foreach (Schema::connection($connection->getName())->getTables($connection->getDatabaseName()) as $table) {
                if (is_string($table['engine'] ?? null) && strcasecmp($table['engine'], 'InnoDB') !== 0) {
                    $tables[] = $table['name'];
                }
            }
            sort($tables);
        } catch (Throwable) {
            return new Finding('transactions', Finding::CRITICAL, false);
        }

        return new Finding('transactions', Finding::CRITICAL, $tables === [], $tables === [] ? null : implode(', ', $tables));
    }

    /** A hashed script of the build, to check headers of static files. */
    private function assetPath(): ?string
    {
        $manifest = public_path('build/manifest.json');
        $data = is_file($manifest) ? json_decode((string) file_get_contents($manifest), true) : null;

        if (! is_array($data)) {
            return null;
        }

        foreach ($data as $entry) {
            if (is_array($entry) && is_string($entry['file'] ?? null) && str_ends_with($entry['file'], '.js')) {
                return '/build/'.$entry['file'];
            }
        }

        return null;
    }

    private function get(string $url): ?Response
    {
        try {
            return $this->http->withoutRedirecting()->connectTimeout(5)->timeout(5)->withHeaders(['Accept' => 'text/html'])->get($url);
        } catch (Throwable) {
            return null;
        }
    }
}
