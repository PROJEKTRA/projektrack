<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// "save <file>" keeps every row of every table; "compare <file>" fails when a
// migration changed or lost one of them. New columns and new rows are fine.
require getcwd().'/vendor/autoload.php';
$app = require getcwd().'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
// Laravel would print an uncaught error and still exit with 0.
set_exception_handler(function (Throwable $e): never {
    fwrite(STDERR, $e.PHP_EOL);
    exit(1);
});

[, $mode, $file] = $argv;

/** @return list<array<string, mixed>> */
function rows(string $table): array
{
    return DB::table($table)->get()
        ->map(fn (object $row): array => array_map(fn (mixed $v): mixed => is_resource($v) ? bin2hex((string) stream_get_contents($v)) : $v, (array) $row))
        ->all();
}

/** @param array<string, mixed> $row */
function key_of(array $row): string
{
    ksort($row);

    return (string) json_encode($row, JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
}

if ($mode === 'save') {
    $all = [];
    foreach (Schema::getTableListing(Schema::getCurrentSchemaName(), false) as $table) {
        $all[$table] = rows($table);
    }
    file_put_contents($file, json_encode($all, JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR));
    echo count($all).' tables, '.array_sum(array_map('count', $all))." rows\n";
    // "compare" skips an empty table, so the tables that migrations rebuild or fill must hold rows
    // now, or the test would pass over them without looking. A table the start version lacks is skipped.
    $empty = array_filter(['timers', 'recurring_bookings', 'recurring_booking_answers', 'time_entries', 'quote_versions', 'project_members', 'project_role_permissions', 'role_permissions'], fn (string $table): bool => isset($all[$table]) && $all[$table] === []);
    foreach ($empty as $table) {
        echo "FAIL  {$table}: no rows, the seed does not cover the migrations of it\n";
    }
    exit($empty === [] ? 0 : 1);
}

/** @var array<string, list<array<string, mixed>>> $before */
$before = json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
$failed = 0;
foreach ($before as $table => $old) {
    // The migrations record what they grant, so the head of the audit chain moves on.
    if ($old === [] || $table === 'audit_chain_heads') {
        continue;
    }
    $now = array_count_values(array_map(fn (array $row): string => key_of(array_intersect_key($row, $old[0])), rows($table)));
    $lost = 0;
    foreach (array_count_values(array_map(key_of(...), $old)) as $row => $count) {
        $lost += max(0, $count - ($now[$row] ?? 0));
    }
    if ($lost > 0) {
        $failed++;
        echo "FAIL  {$table}: {$lost} of ".count($old)." rows changed or gone\n";
    }
}
echo count($before)." tables compared, {$failed} with changed or lost rows\n";
exit($failed === 0 ? 0 : 1);
