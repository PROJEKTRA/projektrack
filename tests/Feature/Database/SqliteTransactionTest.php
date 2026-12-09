<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Illuminate\Support\Facades\DB;

/*
 * QA-34: on SQLite (plain hosting profile) two bookings of the timesheet in
 * quick succession ended in a 500. Row locks do not exist there, and a
 * transaction started as DEFERRED reads first and only then asks for the write
 * lock; SQLite refuses that upgrade at once ("database is locked") instead of
 * waiting. Transactions take the write lock when they begin, so a second one
 * waits for the first.
 */

it('takes the write lock of SQLite when a transaction begins, so a parallel one waits (QA-34)', function () {
    $file = tempnam(sys_get_temp_dir(), 'ptk-sqlite-');
    config(['database.connections.qa34' => [...config()->array('database.connections.sqlite'), 'database' => $file]]);
    $other = new PDO('sqlite:'.$file, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 0]);

    try {
        $connection = DB::connection('qa34');
        $connection->statement('create table cells (minutes integer)');

        $connection->transaction(function () use ($other): void {
            // Another request that wants to write now has to wait: the lock is taken.
            expect(fn () => $other->exec('BEGIN IMMEDIATE'))->toThrow(PDOException::class, 'locked');
        });
    } finally {
        DB::purge('qa34');
        $other = null;
        @unlink($file);
    }
});
