<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

/*
 * Prints one line per table of a backup: name, row count and a hash of all
 * rows, independent of their order. Used by tests/backup/round-trip.sh.
 * Arguments: tables to leave out.
 */

use App\Backup\Backups;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$skip = array_slice($argv, 1);
foreach ($app->make(Backups::class)->tables() as $table) {
    if (in_array($table, $skip, true)) {
        continue;
    }
    $rows = [];
    foreach (DB::table($table)->cursor() as $row) {
        $row = (array) $row;
        ksort($row);
        $rows[] = json_encode($row, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }
    sort($rows);
    echo $table.' '.count($rows).' '.hash('sha256', implode("\n", $rows)).PHP_EOL;
}
