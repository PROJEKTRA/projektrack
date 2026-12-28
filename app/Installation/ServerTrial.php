<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Installation;

use Illuminate\Database\Connection;
use Illuminate\Database\MySqlConnection;
use Illuminate\Mail\MailManager;
use Illuminate\Support\Facades\DB;
use PDO;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Throwable;

/**
 * Tries the database and the mail server before their values are kept
 * (S-1874). What a server answers can hold the account, so it is neither
 * shown nor logged.
 */
class ServerTrial
{
    /** Seconds for each server: both and the page itself fit into the time of a web page. */
    private const int SECONDS = 8;

    private const string NAME = 'installer';

    /**
     * @param  array{host: string, port: string, name: string, user: string, password: string}  $with
     * @return array{driver: string, problem: string|null} "unreachable", "company" (an installation is in it) or "filled"
     */
    public function database(#[\SensitiveParameter] array $with): array
    {
        try {
            $connection = $this->connect($with);
            $driver = $connection instanceof MySqlConnection && ! $connection->isMaria() ? 'mysql' : 'mariadb';
            $schema = $connection->getSchemaBuilder();
            $tables = $schema->getTableListing($connection->getDriverName() === 'sqlite' ? null : $schema->getCurrentSchemaName(), false);

            return ['driver' => $driver, 'problem' => match (true) {
                in_array('tenants', $tables, true) && $connection->table('tenants')->exists() => 'company',
                $tables !== [] => 'filled',
                default => null,
            }];
        } catch (Throwable) {
            return ['driver' => 'mysql', 'problem' => 'unreachable'];
        } finally {
            DB::purge(self::NAME);
        }
    }

    /** @param  array{host: string, port: string, name: string, user: string, password: string}  $with */
    protected function connect(#[\SensitiveParameter] array $with): Connection
    {
        // The settings the application has for MySQL, with these values in them.
        $settings = config()->array('database.connections.mysql');
        $connection = DB::connectUsing(self::NAME, [
            ...$settings,
            'url' => null,
            'unix_socket' => '',
            'host' => $with['host'],
            'port' => $with['port'],
            'database' => $with['name'],
            'username' => $with['user'],
            'password' => $with['password'],
            'options' => [PDO::ATTR_TIMEOUT => self::SECONDS] + (is_array($settings['options'] ?? null) ? $settings['options'] : []),
        ], true);
        assert($connection instanceof Connection);
        $connection->getPdo();

        return $connection;
    }

    /**
     * Whether the mail server takes the account. No mail is sent.
     *
     * @param  array{scheme: string, host: string, port: string, user: string, password: string}  $with
     */
    public function mail(#[\SensitiveParameter] array $with): bool
    {
        $transport = null;
        try {
            $transport = app(MailManager::class)->createSymfonyTransport([
                ...config()->array('mail.mailers.smtp'),
                'url' => null,
                'scheme' => $with['scheme'],
                'host' => $with['host'],
                'port' => (int) $with['port'],
                'username' => $with['user'],
                'password' => $with['password'],
                'require_tls' => true,
                'timeout' => self::SECONDS,
            ]);
            if (! $transport instanceof EsmtpTransport) {
                return false;
            }
            $transport->start();

            return true;
        } catch (Throwable) {
            return false;
        } finally {
            if ($transport instanceof EsmtpTransport) {
                $transport->stop();
            }
        }
    }
}
