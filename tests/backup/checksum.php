<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

/*
 * Prints one line per table of a backup: name, row count and a hash of all
 * rows, independent of their order. Used by tests/backup/round-trip.sh.
 * Arguments: tables to leave out (table), columns to leave out (table.column)
 * and values a restore changes on purpose (table.column:from=to).
 */

use App\Backup\Backups;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$skip = [];
$columns = [];
$values = [];
foreach (array_slice($argv, 1) as $argument) {
    if (preg_match('/^(\w+)\.(\w+):(.*)=(.*)$/', $argument, $m) === 1) {
        $values[$m[1]][$m[2]] = [$m[3], $m[4]];
    } elseif (preg_match('/^(\w+)\.(\w+)$/', $argument, $m) === 1) {
        $columns[$m[1]][] = $m[2];
    } else {
        $skip[] = $argument;
    }
}
foreach ($app->make(Backups::class)->tables() as $table) {
    if (in_array($table, $skip, true)) {
        continue;
    }
    $rows = [];
    foreach (DB::table($table)->cursor() as $row) {
        $row = (array) $row;
        foreach ($columns[$table] ?? [] as $column) {
            unset($row[$column]);
        }
        foreach ($values[$table] ?? [] as $column => [$from, $to]) {
            if (($row[$column] ?? null) === $from) {
                $row[$column] = $to;
            }
        }
        ksort($row);
        $rows[] = json_encode($row, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }
    sort($rows);
    echo $table.' '.count($rows).' '.hash('sha256', implode("\n", $rows)).PHP_EOL;
}
