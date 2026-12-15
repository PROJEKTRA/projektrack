<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Authorization\RoleManager;
use App\Models\Role;
use App\Models\User;
use Inertia\Testing\AssertableInertia;

/*
 * About > What's new (QA-65): every released version with its notes, newest
 * first, in the language of the user, so nobody reads the 0.9 list any more.
 * Version names tell the exact version, so only administrators get them (INV-10).
 */

function aboutAdmin(string $locale): User
{
    $user = User::factory()->withTwoFactor()->create(['locale' => $locale]);
    app(RoleManager::class)->assign($user, Role::query()->where('key', 'admin')->firstOrFail());

    return $user;
}

it('lists the release notes of every version, newest first, in the language of the user', function () {
    $this->actingAs(aboutAdmin('bs'))->get('/about')
        ->assertOk()
        ->assertInertia(function (AssertableInertia $page) {
            $releases = $page->toArray()['props']['releases'];
            $versions = array_column($releases, 'version');

            expect($versions)->toContain('0.16', '0.15', '0.14', '0.13', '0.12', '0.11', '0.9')
                ->and($versions[0])->toBe('0.16')
                ->and(array_search('0.11', $versions, true))->toBeLessThan(array_search('0.9', $versions, true))
                ->and($releases[0]['html'])->toContain('Šta je novo u 0.16')->toContain('<table>');
        });
});

it('shows English notes to an English user and never passes raw HTML through', function () {
    $this->actingAs(aboutAdmin('en'))->get('/about')
        ->assertOk()
        ->assertInertia(function (AssertableInertia $page) {
            $first = $page->toArray()['props']['releases'][0];
            expect($first['html'])->toContain('What is new in 0.16')->not->toContain('<script');
        });
});

it('tells a person who is no administrator nothing about the version', function () {
    $this->actingAs(User::factory()->create(['locale' => 'en']))->get('/about')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->where('releases', [])->where('version', null));
});
