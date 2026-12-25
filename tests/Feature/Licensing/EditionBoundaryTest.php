<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

/*
 * BL-028: the Community edition (AGPL) must not depend on the commercial code under ee/. Files
 * outside ee/ never name a class of an ee module, so the Community edition runs, and is built,
 * without that folder. The licence code of the core signs and verifies with libsodium.
 */

/** @return list<string> The keys of the modules under ee/modules. */
function eeModuleKeys(): array
{
    return array_map('basename', glob(base_path('ee/modules/*'), GLOB_ONLYDIR) ?: []);
}

/** @return list<string> Source files that are not part of the commercial edition. */
function communityFiles(): array
{
    $files = [];
    // resources/js/actions, routes and wayfinder are generated from all modules and not committed.
    foreach (['app', 'modules', 'routes', 'config', 'database', 'bootstrap', 'resources/js'] as $dir) {
        if (! is_dir(base_path($dir))) {
            continue;
        }
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(base_path($dir), FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if ($file->isFile() && preg_match('/\.(php|ts|vue)$/', $file->getFilename()) === 1
                && preg_match('#/(node_modules/|resources/js/(actions|routes|wayfinder)/)#', str_replace('\\', '/', $file->getPathname())) !== 1) {
                $files[] = $file->getPathname();
            }
        }
    }

    return $files;
}

it('has no file outside ee that names a class of an ee module', function () {
    $keys = eeModuleKeys();
    expect($keys)->not->toBeEmpty();

    $pattern = '/Modules\\\\\\\\?('.implode('|', $keys).')\\\\/';
    $found = [];
    foreach (communityFiles() as $path) {
        if (preg_match($pattern, (string) file_get_contents($path)) === 1) {
            $found[] = str_replace(base_path().DIRECTORY_SEPARATOR, '', $path);
        }
    }

    expect($found)->toBe([]);
})->skip(fn (): bool => ! is_dir(base_path('ee/modules')), 'Needs the commercial editions');

it('requires libsodium in composer.json, as the licence, backup and release code use it', function () {
    $composer = json_decode((string) file_get_contents(base_path('composer.json')), true);

    expect($composer['require'])->toHaveKey('ext-sodium');
});
