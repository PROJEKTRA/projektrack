<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Illuminate\Support\Facades\File;

it('deletes working copies a stopped process left behind, and none in use (S-1850)', function () {
    $folder = storage_path('framework/sheets');
    File::ensureDirectoryExists($folder, 0700);
    [$old, $new] = ["{$folder}/test-old.tmp", "{$folder}/test-new.tmp"];
    file_put_contents($old, 'x');
    file_put_contents($new, 'x');
    touch($old, time() - 4000);

    $this->artisan('projektrack:working-files:prune')->assertSuccessful();
    expect(is_file($old))->toBeFalse()->and(is_file($new))->toBeTrue();
    unlink($new);
});
