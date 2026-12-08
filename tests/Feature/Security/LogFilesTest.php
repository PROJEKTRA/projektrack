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

it('takes the mode from LOG_PERMISSION when it keeps other accounts out', function (?string $value, int $mode) {
    $set = function (?string $value): void {
        if ($value === null) {
            putenv('LOG_PERMISSION');
            unset($_ENV['LOG_PERMISSION'], $_SERVER['LOG_PERMISSION']);
        } else {
            putenv("LOG_PERMISSION={$value}");
            $_ENV['LOG_PERMISSION'] = $_SERVER['LOG_PERMISSION'] = $value;
        }
    };
    $set($value);

    try {
        $config = require config_path('logging.php');
    } finally {
        $set(null);
    }

    foreach (['single', 'daily', 'monthly'] as $channel) {
        expect($config['channels'][$channel]['permission'])->toBe($mode);
    }
})->with([
    'not set' => [null, 0600],
    'shared group' => ['0660', 0660],
    'group reads' => ['640', 0640],
    'readable by everybody' => ['0644', 0600],
    'writable by everybody' => ['0777', 0600],
    'owner cannot write' => ['0460', 0600],
    'not a mode' => ['rw-rw----', 0600],
    'empty' => ['', 0600],
]);
