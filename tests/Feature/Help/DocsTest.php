<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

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
            ->and($read('1.0.0/en/release-notes.html'))->toContain('<h2')
            // A card for each role, one step from its guide (S-1770).
            ->and($read('1.0.0/bs/employee.html'))->toContain('href="card-employee.html"')
            ->and($read('1.0.0/bs/card-employee.html'))->toContain('<body class="card">', '<table>')
            ->and($read('1.0.0/de/index.html'))->toContain('card-admin.html')
            // The search field waits for its script; without it the page is as before (S-1771).
            ->and($read('1.0.0/bs/index.html'))->toContain('data-docs-search hidden', 'src="../docs-search.js"')
            ->and($read('index.html'))->not->toContain('<script');
        foreach (['bs', 'en', 'de'] as $locale) {
            $chapters = json_decode(Str::between($read("1.0.0/{$locale}/search-index.js"), 'window.docsIndex = ', ";\n"), true, flags: JSON_THROW_ON_ERROR);
            expect(count($chapters))->toBeGreaterThan(100);
            // Every hit leads to a place of its own.
            expect(array_unique(array_column($chapters, 0)))->toHaveCount(count($chapters));
            foreach ($chapters as [$url, $page, $title, $text]) {
                [$file, $id] = [...explode('#', $url), ''];
                expect($page)->not->toBe('')->and($title)->not->toBe('')->and($text)->not->toMatch('/<\/?(?:p|li|td)>/')
                    ->and($id === '' ? is_file("{$folder}/1.0.0/{$locale}/{$file}") : str_contains($read("1.0.0/{$locale}/{$file}"), "id=\"{$id}\""))->toBeTrue($url);
            }
        }
        // Every link leads to a file, and nothing is fetched from elsewhere.
        foreach (File::allFiles("{$folder}/1.0.0") as $file) {
            if ($file->getExtension() !== 'html') {
                continue;
            }
            preg_match_all('/ id="([^"]+)"/', $file->getContents(), $ids);
            expect(array_diff_assoc($ids[1], array_unique($ids[1])))->toBe([], $file->getFilename());
            preg_match_all('/(?:href|src)="([^"#]+)(?:#[^"]*)?"/', $file->getContents(), $found);
            foreach ($found[1] as $link) {
                if (! str_starts_with($link, 'http') && ! str_starts_with($link, 'mailto:')) {
                    expect(is_file($file->getPath().'/'.$link))->toBeTrue($file->getFilename().': '.$link);
                }
            }
            expect(str_replace('<script defer src="../docs-search.js"></script>', '', $file->getContents()))->not->toContain('<script')->not->toMatch('/(?:src|<link[^>]*href)="http/');
        }
    } finally {
        File::deleteDirectory($folder);
        File::deleteDirectory("{$folder}-screens");
    }
});
