<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

/*
 * For tests/amp/update.sh, in the folder of the installation:
 *   (nothing)  asks for the update as the button on the page does; its rights
 *              and its password are tested in tests/Feature/Update. The script
 *              of the update gets places where it waits, so that it is stopped
 *              there and nowhere else: as long as storage/hold-<place> is there
 *              it lies as storage/held-<place>.
 *   work       somebody works with the new version: time, a number, a job
 */

use App\Doctor\DoctorAccess;
use App\Models\User;
use App\Tenancy\TenantContext;
use App\Update\Updates;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require getcwd().'/vendor/autoload.php';
$app = require getcwd().'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (($argv[1] ?? '') === 'work') {
    $entry = (array) DB::table('time_entries')->whereNotNull('approved_at')->first();
    DB::table('time_entries')->insert(['id' => strrev((string) $entry['id'])] + $entry);
    DB::table('time_entries')->where('id', $entry['id'])->update(['duration_minutes' => 7]);
    DB::table('number_sequences')->increment('next_value') > 0 || throw new RuntimeException('There is no series of numbers.');
    DB::table('users')->update(['remember_token' => 'synthetic']);
    exit(0);
}

$operator = $app->make(DoctorAccess::class)->operatorTenant() ?? exit('There is no operator.');
$app->make(TenantContext::class)->run($operator, fn () => $app->make(Updates::class)->request(User::query()->where('email', 'admin@example.test')->firstOrFail(), '0.31.1'));

$file = getcwd().'/storage/update/run.php';
$code = (string) file_get_contents($file);
foreach ([
    'const UPDATE_STEPS' => "function hold_here(string \$base, string \$place): void\n{\n    \$file = \$base.'/storage/%s-'.str_replace('/', '_', \$place);\n    if (@rename(sprintf(\$file, 'hold'), sprintf(\$file, 'held'))) {\n        while (is_file(sprintf(\$file, 'held'))) {\n            usleep(100_000);\n            clearstatcache();\n        }\n    }\n}\n\nconst UPDATE_STEPS",
    '        if (! update_step($base, $step, $state, $talk)) {' => "        hold_here(\$base, 'before-'.\$step);\n        \$well = update_step(\$base, \$step, \$state, \$talk);\n        hold_here(\$base, 'after-'.\$step);\n        if (! \$well) {",
    // The old one is away, the new one is not there yet.
    "        if (file_exists(\$new.'/'.\$path) ?" => "        hold_here(\$base, 'half-'.\$path);\n        if (file_exists(\$new.'/'.\$path) ?",
    '        if (! $had && file_exists($here)' => "        hold_here(\$base, 'undo-'.\$path);\n        if (! \$had && file_exists(\$here)",
    "    @unlink(\$base.'/storage/framework/maintenance.php');\n    \$state['opened'] ??=" => "    hold_here(\$base, 'finish');\n    @unlink(\$base.'/storage/framework/maintenance.php');\n    \$state['opened'] ??=",
] as $from => $to) {
    str_contains($code, $from) || exit("Not found in run.php: {$from}");
    $code = str_replace($from, $to, $code);
}
file_put_contents($file, $code);
