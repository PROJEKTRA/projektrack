<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Tests\Support;

use App\Audit\AuditLog;
use App\Audit\ChainKeys;
use App\I18n\Strings;
use App\I18n\TenantLanguages;
use App\Installation\ServerTrial;
use App\Tenancy\TenantContext;
use Dotenv\Dotenv;
use Illuminate\Contracts\Routing\ResponseFactory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Testing\TestResponse;

/**
 * A server on which the ZIP was just unpacked (S-1874, S-1875): no .env, no
 * key, no database, and folders of its own, never those of the project.
 */
trait InstallerPages
{
    protected string $dir;

    protected const string AT = 'https://app.example.com';

    private mixed $usual;

    protected function unpack(): void
    {
        $this->dir = sys_get_temp_dir().'/installer-'.bin2hex(random_bytes(6));
        foreach (['storage/app', 'storage/framework', 'storage/logs'] as $folder) {
            mkdir("{$this->dir}/{$folder}", 0700, true);
        }
        $this->app->useStoragePath($this->dir.'/storage');
        $this->app->useEnvironmentPath($this->dir);
        $this->app->loadEnvironmentFrom('.env');
        $this->app->make(TenantContext::class)->forget();
        $this->usual = ['database.default' => config('database.default'), 'cache.default' => config('cache.default'), 'app.key' => config('app.key'), 'session.driver' => config('session.driver')];
        config([
            'app.key' => null,
            'app.url' => 'http://localhost',
            'app.debug' => false,
            'i18n.pseudo' => false,
            // As in deploy/amp/env.example.
            'i18n.locales' => ['bs', 'en', 'de'],
            'i18n.cache_path' => $this->dir.'/strings',
            // Whatever asks a database, a cache or a session fails: nothing of them is there yet.
            'database.default' => 'nowhere',
            'cache.default' => 'nowhere',
            'session.driver' => 'nowhere',
            'database.connections.nowhere' => ['driver' => 'mysql', 'host' => '127.0.0.1', 'port' => 1, 'database' => 'nowhere', 'username' => '', 'password' => '', 'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci', 'prefix' => ''],
            'cache.stores.nowhere' => ['driver' => 'database', 'connection' => 'nowhere', 'table' => 'cache'],
        ]);
        $this->forgetBuilt();
        $this->withHeader('Accept-Language', 'bs');
    }

    protected function tidy(): void
    {
        // The test database is rolled back on its own connection.
        config($this->usual);
        $this->forgetBuilt();
        DB::purge('fresh');
        File::deleteDirectory($this->dir);
    }

    /** What the next request finds after .env was written: its values, and $database behind them. */
    protected function restart(string $database = 'fresh'): void
    {
        $env = $this->environment();
        config([
            'app.key' => $env['APP_KEY'],
            'app.url' => $env['APP_URL'],
            'app.env' => $env['APP_ENV'],
            'backup.public_key' => $env['BACKUP_PUBLIC_KEY'],
            'database.default' => $database,
            'cache.default' => 'array',
            'mail.default' => 'array',
            'queue.default' => 'sync',
            'session.driver' => 'array',
        ]);
        $this->forgetBuilt();
    }

    /** What was built with other settings: a new process has none of it yet. */
    private function forgetBuilt(): void
    {
        foreach (['session', 'session.store', 'redirect', 'encrypter', 'cache', 'cache.store', ResponseFactory::class, ChainKeys::class, AuditLog::class, TenantLanguages::class, Strings::class] as $built) {
            $this->app->forgetInstance($built);
        }
    }

    /** An empty database of its own. */
    protected function emptyDatabase(): void
    {
        touch($this->dir.'/fresh.sqlite');
        config(['database.connections.fresh' => ['driver' => 'sqlite', 'database' => $this->dir.'/fresh.sqlite', 'prefix' => '', 'foreign_key_constraints' => true]]);
        DB::purge('fresh');
    }

    /** @return array<string, string|null> */
    protected function environment(): array
    {
        return Dotenv::parse((string) file_get_contents($this->dir.'/.env'));
    }

    protected function code(): string
    {
        return trim((string) file_get_contents($this->dir.'/storage/app/install-code.txt'));
    }

    /** The answer of both servers, without asking one. */
    protected function servers(?string $database = null, bool $mail = true): void
    {
        $this->app->instance(ServerTrial::class, new class($database, $mail) extends ServerTrial
        {
            /** @var list<array<string, string>> */
            public array $asked = [];

            public function __construct(private readonly ?string $database, private readonly bool $mail) {}

            public function database(array $with): array
            {
                $this->asked[] = $with;

                return ['driver' => 'mariadb', 'problem' => $this->database];
            }

            public function mail(array $with): bool
            {
                $this->asked[] = $with;

                return $this->mail;
            }
        });
    }

    /** Enters the code; the browser keeps what it got. */
    protected function enter(?string $code = null): TestResponse
    {
        $this->get(self::AT.'/install');
        $response = $this->post(self::AT.'/install', ['step' => 'code', 'code' => $code ?? $this->code()]);
        foreach ($response->headers->getCookies() as $cookie) {
            $this->withUnencryptedCookie($cookie->getName(), (string) $cookie->getValue());
        }

        return $response;
    }

    /** Sends the form of the page that is open, with its hidden fields. */
    protected function send(array $fields = [], string $at = self::AT): TestResponse
    {
        preg_match_all('/<input type="hidden" name="([a-z_]+)" value="([^"]*)"/', (string) $this->get($at.'/install')->getContent(), $hidden, PREG_SET_ORDER);

        return $this->post($at.'/install', $fields + array_column($hidden, 2, 1));
    }

    /** @return array<string, string> */
    protected function connections(array $other = []): array
    {
        return $other + [
            'db_host' => 'db.example.com', 'db_port' => '3306', 'db_name' => 'site', 'db_user' => 'site_user', 'db_password' => 'Synthetic-db-1',
            'mail_host' => 'mail.example.com', 'mail_port' => '465', 'mail_security' => 'smtps', 'mail_user' => 'noreply@example.com', 'mail_password' => 'Synthetic-mail-1', 'mail_from' => 'noreply@example.com',
        ];
    }
}
