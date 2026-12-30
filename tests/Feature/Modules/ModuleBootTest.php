<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Modules\ModuleRegistry;
use Illuminate\Support\Facades\Process;

it('boots the application with every shipped module manifest valid', function () {
    $registry = app(ModuleRegistry::class);

    expect($registry)->toBe(app(ModuleRegistry::class))
        ->and($registry->rejected())->toBe([]);
});

it('boots with every module before the installation has a key', function () {
    // As "composer install" on a new machine: no module may need the key only to be there.
    $made = Process::path(base_path())->env(['APP_KEY' => ''])->run([PHP_BINARY, 'artisan', 'about', '--only=environment']);

    expect($made->output())->not->toContain('APP_KEY')->and($made->successful())->toBeTrue($made->errorOutput());
});
