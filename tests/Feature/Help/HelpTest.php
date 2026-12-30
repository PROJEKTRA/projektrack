<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Help\HelpLibrary;
use App\Models\User;
use App\Modules\TenantModules;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia;
use Symfony\Component\Finder\Finder;

it('explains every page in every language of the guides', function () {
    $pages = collect(['app', 'modules', 'ee/modules'])
        ->flatMap(fn (string $dir): array => is_dir(base_path($dir)) ? iterator_to_array(Finder::create()->files()->in(base_path($dir))->name('*.php')->notPath('tests'), false) : [])
        ->flatMap(function (SplFileInfo $file): array {
            preg_match_all("/(?:Inertia::render\\(|this->show\\((?='\\w+::))'([^']+)'/", (string) file_get_contents($file->getPathname()), $found);

            return $found[1];
        })
        // Before sign-in, behind a link of a customer and in the portal of customers there is no help beside the page.
        ->reject(fn (string $page): bool => str_starts_with($page, 'auth/') || str_starts_with($page, 'shared/') || str_ends_with($page, '::Shared') || str_contains($page, '::portal/'))
        ->unique()->values()->all();
    expect(count($pages))->toBeGreaterThan(40);

    $order = [];
    foreach (['bs', 'en', 'de'] as $locale) {
        $guides = app(HelpLibrary::class)->guides($locale, 'Firma Alfa');
        $topics = collect($guides)->flatMap(fn (array $g): array => $g['topics']);
        expect(array_values(array_diff($pages, $topics->flatMap(fn (array $t): array => $t['pages'])->all())))->toBe([], $locale);
        foreach ($guides as $guide) {
            expect($guide['title'])->not->toBe('');
            foreach ($guide['topics'] as $topic) {
                expect($topic['html'])->not->toBe('')->not->toContain('Projektrack')->not->toContain('help:');
            }
        }
        $order[$locale] = $topics->map(fn (array $t): array => [$t['id'], $t['pages']])->all();
    }
    // The same chapters in the same order.
    expect($order['en'])->toBe($order['bs'])->and($order['de'])->toBe($order['bs']);
});

it('gives the guides to signed-in people in their language, without any other server', function () {
    Http::preventStrayRequests();
    $this->get('/help')->assertRedirect('/login');
    app()->forgetScopedInstances();
    $this->actingAs(User::factory()->withTwoFactor()->create(['locale' => 'en']))->getJson('/help')->assertOk()
        ->assertJsonPath('guides.0.key', 'terms')->assertJsonPath('guides.0.topics.0.id', 'way')
        ->assertJsonPath('guides.1.key', 'employee')->assertJsonPath('guides.1.topics.0.title', 'Set your password')->assertJsonPath('guides.1.topics.0.id', null);
    expect(app(HelpLibrary::class)->folder('de-AT'))->toBe(base_path('docs/user/de'))
        ->and(app(HelpLibrary::class)->folder('fr'))->toBe(base_path('docs/user/en'))
        ->and(app(HelpLibrary::class)->folder('../../app'))->toBe(base_path('docs/user/en'));
});

it('tells a page which modules the company has, so no explanation names another one, and nobody before sign-in (S-2116)', function () {
    app(TenantModules::class)->enable('timesheets');
    $this->actingAs(User::factory()->withTwoFactor()->create())->get('/dashboard')
        ->assertInertia(fn (AssertableInertia $page) => $page->where('modules', ['crm', 'projects', 'timesheets']));
    auth()->logout();
    $this->get('/login')->assertInertia(fn (AssertableInertia $page) => $page->where('modules', []));
});
