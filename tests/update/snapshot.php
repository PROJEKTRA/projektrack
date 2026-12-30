<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

/*
 * Used by tests/update/snapshot.sh (S-1878):
 *   make       a snapshot named "ci"
 *   ruin       what a bad update may leave: tables changed, added, gone, emptied, a database half changed
 *   put-back   the snapshot
 *   structure  how every table is made, for a comparison
 */

use App\Update\Snapshot;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$snapshot = $app->make(Snapshot::class);
$started = microtime(true);
switch ($argv[1] ?? '') {
    case 'make':
        print_r($snapshot->make('ci'));
        break;
    case 'ruin':
        DB::statement('SET FOREIGN_KEY_CHECKS = 0');
        Schema::table('users', fn (Blueprint $table) => $table->renameColumn('name', 'full_name'));
        Schema::table('invoices', fn (Blueprint $table) => $table->dropColumn('content_hash'));
        Schema::table('time_entries', fn (Blueprint $table) => $table->string('extra', 20)->default('x'));
        Schema::create('brand_new', function (Blueprint $table): void {
            $table->id();
            $table->foreignUlid('tenant_id')->constrained();
        });
        Schema::drop('audit_log');
        DB::table('time_entries')->where('duration_minutes', '>', 30)->update(['duration_minutes' => 1]);
        DB::table('number_sequences')->delete();
        break;
    case 'put-back':
        print_r($snapshot->putBack('ci'));
        $snapshot->forget('ci');
        break;
    case 'structure':
        foreach (Schema::getTableListing(DB::connection()->getDatabaseName(), false) as $table) {
            // The number of the next id is part of it. MySQL names the character set of a column that came from a written
            // collation, although it is the one the table has anyway.
            echo str_replace(' CHARACTER SET utf8mb4 COLLATE', ' COLLATE', array_values((array) DB::selectOne("SHOW CREATE TABLE `{$table}`"))[1])."\n";
        }
        break;
    default:
        exit(2);
}
fprintf(STDERR, "%s: %.1f s, %d MB\n", $argv[1], microtime(true) - $started, memory_get_peak_usage(true) / 1_000_000);
