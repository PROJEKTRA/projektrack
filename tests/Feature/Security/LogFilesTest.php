<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;

/*
 * BL-030: on a shared host the log files are readable by their owner only.
 */

it('writes log files readable by their owner only', function (string $channel) {
    $dir = sys_get_temp_dir().'/logs-'.bin2hex(random_bytes(6));
    mkdir($dir);

    try {
        $config = config("logging.channels.{$channel}");
        expect($config['permission'] ?? null)->toBe(0600);

        Log::build([...$config, 'path' => $dir.'/laravel.log'])->info('synthetic entry');

        $files = glob($dir.'/*.log') ?: [];
        expect($files)->toHaveCount(1);
        // Windows has no Unix file modes; CI checks them on Linux.
        if (PHP_OS_FAMILY !== 'Windows') {
            clearstatcache();
            expect(fileperms($files[0]) & 0777)->toBe(0600);
        }
    } finally {
        File::deleteDirectory($dir);
    }
})->with(['single', 'daily', 'monthly']);
