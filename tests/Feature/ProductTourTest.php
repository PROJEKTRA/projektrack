<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Api\ApiTokens;
use App\Authorization\RoleManager;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\TenantContext;
use Database\Seeders\E2eSeeder;
use Inertia\Testing\AssertableInertia;

/*
 * S-1714: the server only remembers, per person, that the product tour was
 * finished or skipped; the steps follow the permissions in the browser.
 */

function tourUser(): User
{
    return User::factory()->withTwoFactor()->create(['locale' => 'en']);
}

/** An integration user: the role may use API tokens. */
function tourToken(User $user, array $scopes): string
{
    $role = Role::query()->where('key', 'employee')->firstOrFail();
    app(RoleManager::class)->grant($role, ['core.api_tokens.manage']);
    app(RoleManager::class)->assign($user, $role);

    return app(ApiTokens::class)->create($user, 'tour', $scopes, 30)['secret'];
}

it('tells the pages that a person never saw the tour, and remembers it for that person only', function () {
    $user = tourUser();
    $other = tourUser();

    $this->actingAs($user->fresh())->get('/dashboard')
        ->assertInertia(fn (AssertableInertia $page) => $page->where('auth.user.tour_seen_at', null));

    $this->freezeSecond();
    $this->postJson('/me/tour')->assertOk()->assertExactJson(['seen_at' => now()->toIso8601String()]);

    expect($user->fresh()->tour_seen_at?->toIso8601String())->toBe(now()->toIso8601String())
        ->and($other->fresh()->tour_seen_at)->toBeNull();
    $this->get('/dashboard')
        ->assertInertia(fn (AssertableInertia $page) => $page->whereNot('auth.user.tour_seen_at', null));
});

it('keeps the first time when the tour is closed again after a restart', function () {
    $user = tourUser();
    $this->actingAs($user)->postJson('/me/tour')->assertOk();
    $first = $user->fresh()->tour_seen_at;

    $this->travel(5)->minutes();
    $this->postJson('/me/tour')->assertOk()->assertJsonPath('seen_at', $first?->toIso8601String());

    expect($user->fresh()->tour_seen_at?->equalTo($first))->toBeTrue();
});

it('refuses somebody who is not signed in', function () {
    $this->postJson('/me/tour')->assertUnauthorized();
    $this->postJson('/api/v1/me/tour')->assertUnauthorized();
});

it('remembers it over the API for the token user, with the write scope only', function () {
    $user = tourUser();
    $other = tourUser();

    $this->withToken(tourToken($user, ['core:read']))->postJson('/api/v1/me/tour')->assertForbidden();
    expect($user->fresh()->tour_seen_at)->toBeNull();

    auth()->forgetGuards();
    $this->withToken(tourToken($user, ['core:write']))->postJson('/api/v1/me/tour')->assertOk()->assertJsonStructure(['seen_at']);

    expect($user->fresh()->tour_seen_at)->not->toBeNull()
        ->and($other->fresh()->tour_seen_at)->toBeNull();
});

it('stays inside the tenant of the person', function () {
    $secret = tourToken(tourUser(), ['core:write']);
    Tenant::factory()->withDomain('other.test')->create();

    $this->withToken($secret)->postJson('http://other.test/api/v1/me/tour')->assertUnauthorized();

    expect(app(TenantContext::class)->run($this->tenant, fn (): int => User::query()->whereNotNull('tour_seen_at')->count()))->toBe(0);
});

it('does not start by itself for the people of the browser tests', function () {
    $source = (string) file_get_contents((string) (new ReflectionClass(E2eSeeder::class))->getFileName());

    // Only the user of the tour's own test starts with it (tests/e2e/tour.spec.ts).
    expect($source)->toContain("'tour_seen_at' => \$key === 'tour' ? null : now()");
});
