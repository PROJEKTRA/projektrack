<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Illuminate\Support\Facades\File;

it('writes the documentation of a release as a website beside older versions', function () {
    $folder = storage_path('framework/testing/docs-'.uniqid());
    File::ensureDirectoryExists("{$folder}/0.1.0");
    File::ensureDirectoryExists("{$folder}-screens/de");
    File::put("{$folder}-screens/de/timesheets-week.png", 'x');
    config(['app.version' => '1.0.0']);
    try {
        $this->artisan('projektrack:docs', ['folder' => $folder, '--screens' => "{$folder}-screens"])->assertSuccessful();
        $read = fn (string $file): string => (string) file_get_contents("{$folder}/{$file}");
        expect($read('index.html'))->toContain('1.0.0/bs/index.html', '0.1.0/bs/index.html', 'noindex')
            ->and($read('robots.txt'))->toContain('Disallow: /')
            ->and($read('1.0.0/de/employee.html'))->toContain('Woche buchen', '../screens/de/timesheets-week.png')->not->toContain('help:')
            ->and($read('1.0.0/bs/employee.html'))->toContain('Knjižite sedmicu')->not->toContain('screens/')
            ->and($read('1.0.0/en/server.html'))->toContain('href="docker.html#first-installation"')
            ->and($read('1.0.0/en/docker.html'))->toContain('id="first-installation"')
            ->and($read('1.0.0/en/api.html'))->toContain('GET /')
            ->and($read('1.0.0/en/release-notes.html'))->toContain('<h2');
        // Every link leads to a file, and nothing is fetched from elsewhere.
        foreach (File::allFiles("{$folder}/1.0.0") as $file) {
            if ($file->getExtension() !== 'html') {
                continue;
            }
            preg_match_all('/(?:href|src)="([^"#]+)(?:#[^"]*)?"/', $file->getContents(), $found);
            foreach ($found[1] as $link) {
                if (! str_starts_with($link, 'http') && ! str_starts_with($link, 'mailto:')) {
                    expect(is_file($file->getPath().'/'.$link))->toBeTrue($file->getFilename().': '.$link);
                }
            }
            expect($file->getContents())->not->toContain('<script')->not->toMatch('/(?:src|<link[^>]*href)="http/');
        }
    } finally {
        File::deleteDirectory($folder);
        File::deleteDirectory("{$folder}-screens");
    }
});
