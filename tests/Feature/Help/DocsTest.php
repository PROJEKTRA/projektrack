<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Api\ApiTokens;
use App\Authorization\RoleManager;
use App\I18n\StringCatalog;
use App\Models\Role;
use App\Models\User;
use App\Modules\TenantModules;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

it('writes the documentation of a release as a website beside older versions', function () {
    $folder = storage_path('framework/testing/docs-'.uniqid());
    File::ensureDirectoryExists("{$folder}/0.1.0");
    File::ensureDirectoryExists("{$folder}-screens/de");
    File::put("{$folder}-screens/de/timesheets-week.png", 'x');
    File::put("{$folder}-screens/de/tutorial-first-invoice-2.png", 'x');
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
            ->and($read('1.0.0/de/index.html'))->toContain('card-admin.html', 'terms.html')->not->toContain('card-terms')
            // Whole tasks step by step, with the words of the pages and a picture of the step (S-1818).
            ->and($read('1.0.0/de/first-invoice.html'))->toContain('<strong>Neuer Kunde</strong>', '<h2 id="1-', '<h2 id="9-', 'alt="2. Legen Sie das Projekt an" src="../screens/de/tutorial-first-invoice-2.png"')
            ->and($read('1.0.0/bs/employee-week.html'))->toContain('<strong>Pošalji sedmicu</strong>')->not->toContain('screens/')
            ->and($read('1.0.0/bs/index.html'))->toContain('project-report.html')
            ->and($read('1.0.0/bs/search-index.js'))->toContain('first-invoice.html#7-')
            ->and($read('1.0.0/de/developer-guide.html'))->toContain('<div lang="en">', 'id="web-hooks"', 'X-Signature')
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

it('writes the tutorials with texts that exist, the same steps in every language', function () {
    $steps = [];
    foreach (['bs', 'en', 'de'] as $locale) {
        foreach (glob(base_path("docs/tutorials/{$locale}/*.md")) ?: [] as $file) {
            $text = (string) file_get_contents($file);
            preg_match_all('/\{([a-z_]+:[a-z_.]+)\}/', $text, $labels);
            foreach ($labels[1] as $label) {
                expect(app(StringCatalog::class)->message($locale, $label))->not->toBeNull("{$locale} {$label}");
            }
            $steps[basename($file)][$locale] = [preg_match_all('/^## \d+\. /m', $text), $labels[1]];
        }
    }
    expect(array_keys($steps))->toHaveCount(3);
    foreach ($steps as $languages) {
        expect($languages['en'][0])->toBeGreaterThan(5)->and($languages['bs'])->toEqual($languages['en'])->and($languages['de'])->toEqual($languages['en']);
    }
});

it('names only addresses in the developer guide that exist, and its examples work (S-1819)', function () {
    $guide = (string) file_get_contents(base_path('docs/api/developer-guide.md'));
    $paths = json_decode((string) file_get_contents(base_path('docs/api/openapi.json')), true)['paths'];
    preg_match_all('/(GET|POST|PUT|DELETE) (\/api\/v1[^\s`?]*)/', $guide, $found, PREG_SET_ORDER);
    expect(count($found))->toBeGreaterThan(5);
    foreach ($found as [, $method, $path]) {
        expect($paths[$path][strtolower($method)] ?? null)->not->toBeNull("{$method} {$path}");
    }
    preg_match_all('/`([a-z_]+:[a-z]+)`/', $guide, $scopes);
    $known = array_unique(array_merge(...array_map(fn (array $o): array => array_column($o, 'x-scope'), array_values($paths))));
    expect(array_diff($scopes[1], $known, ['crm:title']))->toBe([]);

    // The examples as they stand.
    $json = function (string $after) use ($guide): array {
        return json_decode(Str::before(Str::after(Str::after($guide, $after), "```json\n"), "\n```"), true, flags: JSON_THROW_ON_ERROR);
    };
    $admin = User::factory()->withTwoFactor()->create(['locale' => 'en']);
    app(RoleManager::class)->assign($admin, Role::query()->where('key', 'admin')->firstOrFail());
    app(TenantModules::class)->enable('crm');
    app(TenantModules::class)->enable('work');
    app(TenantModules::class)->enable('automation');
    $headers = ['Authorization' => 'Bearer '.app(ApiTokens::class)->create($admin->fresh(), 'Guide', ['core:read', 'core:admin', 'crm:read', 'crm:write'], 30)['secret']];
    $me = $this->getJson('/api/v1/me', $headers)->assertOk()->json();
    expect(array_diff(array_keys($json('The answer of `GET /api/v1/me`')), array_keys($me)))->toBe([]);
    $this->postJson('/api/v1/crm/companies', $json('`POST /api/v1/crm/companies`'), $headers)->assertCreated()->assertJsonPath('name', 'Lipa Example');
    $this->postJson('/api/v1/crm/companies', [...$json('`POST /api/v1/crm/companies`'), 'name' => ''], $headers)->assertUnprocessable()->assertHeader('X-RateLimit-Limit', 60)->assertJsonStructure(array_keys($json('An answer with status 422')))->assertJsonStructure(['errors' => ['name']]);
    expect(array_keys($this->getJson('/api/v1/crm/companies?page=1&search=lipa', $headers)->assertOk()->json()))->toEqualCanonicalizing(array_keys($json('Ask for the next one with `page`')));
    $this->postJson('/api/v1/connections/webhooks', $json('`POST /api/v1/connections/webhooks`'), $headers)->assertCreated()->assertJsonStructure(['id', 'secret']);
    expect(array_column($this->getJson('/api/v1/connections', $headers)->assertOk()->json('events'), 'value'))->toContain($json('A call to you looks like this')['event']);
})->skip(fn (): bool => ! is_dir(base_path('ee/modules')), 'Needs the commercial editions');
