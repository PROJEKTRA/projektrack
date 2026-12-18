<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

// The session zone of MySQL and MariaDB is set only when the install asks for it: a pin that is
// always on would move every stored TIMESTAMP of an existing install by the offset of the old
// server zone (R16-SEC-15).
function databaseConfig(?string $zone): array
{
    $previous = getenv('DB_TIMEZONE');
    $zone === null ? putenv('DB_TIMEZONE') : putenv("DB_TIMEZONE={$zone}");
    unset($_ENV['DB_TIMEZONE'], $_SERVER['DB_TIMEZONE']);

    try {
        return require config_path('database.php');
    } finally {
        $previous === false ? putenv('DB_TIMEZONE') : putenv("DB_TIMEZONE={$previous}");
    }
}

it('leaves the session zone of MySQL and MariaDB alone unless DB_TIMEZONE is set', function () {
    $config = databaseConfig(null);

    expect($config['connections']['mysql']['timezone'])->toBeNull()
        ->and($config['connections']['mariadb']['timezone'])->toBeNull();
});

it('pins the session zone when the install says so, and new installs say so', function () {
    $config = databaseConfig('+00:00');

    expect($config['connections']['mysql']['timezone'])->toBe('+00:00')
        ->and($config['connections']['mariadb']['timezone'])->toBe('+00:00')
        ->and(file_get_contents(base_path('.env.example')))->toContain("\nDB_TIMEZONE=+00:00\n");
});
