<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Doctor;

use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * The time zone the database session runs in. Only MySQL and MariaDB have one
 * that can differ from UTC (TIMESTAMP columns follow it); SQLite and PostgreSQL
 * are not asked. Kept apart so the doctor can be tested with any zone.
 */
class DatabaseTimeZone
{
    /** @var list<string> names a session zone can have and still mean UTC */
    private const array UTC = ['UTC', '+00:00', '-00:00', '00:00', 'Z', 'GMT', 'ETC/UTC', 'UNIVERSAL'];

    /** The zone of the session ("SYSTEM" resolved to the one of the server), or null where the question does not arise. */
    public function current(): ?string
    {
        $connection = DB::connection();
        if (! in_array($connection->getDriverName(), ['mysql', 'mariadb'], true)) {
            return null;
        }
        try {
            $row = $connection->selectOne('SELECT @@session.time_zone AS session_zone, @@system_time_zone AS system_zone');
        } catch (Throwable) {
            return null;
        }
        $zone = is_object($row) && is_string($row->session_zone ?? null) ? $row->session_zone : null;

        return $zone === 'SYSTEM' && is_string($row->system_zone ?? null) ? $row->system_zone : $zone;
    }

    public static function isUtc(string $zone): bool
    {
        return in_array(strtoupper(trim($zone)), self::UTC, true);
    }
}
