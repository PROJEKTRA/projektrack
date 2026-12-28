<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Authorization\RoleManager;
use App\Models\AuditEntry;
use App\Models\Role;
use App\Models\User;
use Inertia\Testing\AssertableInertia;

/*
 * S-1790: an invited person checks name, language and time zone once, before anything else.
 */

function startPerson(string $role = 'employee', bool $asks = true): User
{
    $user = User::factory()->create(['name' => 'Emir']);
    app(RoleManager::class)->assign($user, Role::query()->where('key', $role)->firstOrFail());
    $user->forceFill(['asks_profile' => $asks])->save();

    return $user->fresh();
}

it('asks once, saves like the profile and goes on to where the person wanted', function () {
    $person = startPerson();
    $this->actingAs($person)->get('/settings/profile')->assertRedirect('/start');
    $this->get('/start')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page->component('auth/Start')->where('personName', 'Emir')->has('locales')->has('timezones'));

    $this->patch('/start', ['name' => 'Emir H.', 'locale' => 'en', 'timezone' => 'Europe/Berlin', 'email' => 'other@example.test'])->assertRedirect('/settings/profile');
    $saved = $person->fresh();
    expect($saved->only(['name', 'locale', 'timezone', 'asks_profile']))->toBe(['name' => 'Emir H.', 'locale' => 'en', 'timezone' => 'Europe/Berlin', 'asks_profile' => false])
        ->and($saved->email)->toBe($person->email)
        ->and(AuditEntry::query()->where('action', 'users.profile_updated')->sole()->contextData())->toEqual(['fields' => ['name', 'locale', 'timezone']]);

    $this->get('/settings/profile')->assertOk();
    $this->get('/start')->assertRedirect('/dashboard');
});

it('lets the logo through and goes on to the page the person wanted', function () {
    $person = startPerson();
    $this->actingAs($person)->get('/settings/profile')->assertRedirect('/start');
    // A picture on the page itself; without the way through it became the page to go on to.
    foreach (['/brand/logo/1', '/brand/favicon/1'] as $picture) {
        expect($this->get($picture)->headers->get('Location'))->toBeNull();
    }
    $this->patch('/start', ['name' => 'Emir', 'locale' => 'en', 'timezone' => 'Europe/Berlin'])->assertRedirect('/settings/profile');
});

it('takes the values of the company when it is skipped, and does not ask again', function () {
    $person = startPerson();
    $this->actingAs($person)->post('/start/skip')->assertRedirect('/dashboard');
    expect($person->fresh()->only(['name', 'locale', 'timezone', 'asks_profile']))->toBe(['name' => 'Emir', 'locale' => null, 'timezone' => null, 'asks_profile' => false]);
    $this->get('/settings/profile')->assertOk();
});

it('refuses a wrong language and an empty name, and asks on', function () {
    $person = startPerson();
    $this->actingAs($person)->patch('/start', ['name' => '', 'locale' => 'tlh', 'timezone' => 'Moon/Base'])->assertSessionHasErrors(['name', 'locale', 'timezone']);
    expect($person->fresh()->asks_profile)->toBeTrue();
});

it('never shows the page to people who are already there', function () {
    $this->actingAs(startPerson(asks: false))->get('/settings/profile')->assertOk();
});

it('opens no way around the second factor', function () {
    $person = startPerson('admin');
    $this->actingAs($person)->get('/dashboard')->assertRedirect('/start');
    // Another page than the first one is not reached by posting past it either.
    $this->post('/start/skip')->assertRedirect('/dashboard');
    $this->get('/dashboard')->assertRedirect('/settings/security');
    $this->patch('/settings/profile', ['name' => 'X', 'email' => $person->email])->assertRedirect('/settings/security');
});

it('changes nobody else and needs a sign-in', function () {
    $this->get('/start')->assertRedirect('/login');
    $this->patch('/start', ['name' => 'X'])->assertRedirect('/login');
});
