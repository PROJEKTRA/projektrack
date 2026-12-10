<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Authorization\RoleManager;
use App\Models\AuditEntry;
use App\Models\Role;
use App\Models\User;
use App\Notifications\EmailWasChanged;
use App\Notifications\InvitationLink;
use App\Notifications\ResetPasswordLink;
use Illuminate\Auth\Events\Login;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia;

/*
 * Admin > Users (QA-61): change name and address, send a password link,
 * delete, and invite again after the first invitation ran out.
 */

beforeEach(function () {
    Notification::fake();
    $this->admin = User::factory()->withTwoFactor()->create(['locale' => 'en']);
    app(RoleManager::class)->assign($this->admin, manageRole('admin'));
    $this->actingAs($this->admin)->withSession(['auth.password_confirmed_at' => time()]);
});

function manageRole(string $key): Role
{
    return Role::query()->where('key', $key)->firstOrFail();
}

/** A person invited through Admin > Users who has not used the link. */
function invitedPerson(string $email = 'new@example.test'): User
{
    test()->post('/admin/users', ['name' => 'New Person', 'email' => $email, 'roles' => [manageRole('employee')->id]])->assertSessionHasNoErrors();

    return User::query()->where('email', $email)->sole();
}

/** @return array<string, mixed> the row of the person in Admin > Users */
function userRow(User $person): array
{
    $row = null;
    test()->get('/admin/users')->assertInertia(function (AssertableInertia $p) use ($person, &$row) {
        $row = collect($p->toArray()['props']['users']['data'])->firstWhere('id', $person->id);
    });

    return $row;
}

it('invites again after the invitation of 7 days ran out and was cleaned up', function () {
    $person = invitedPerson();
    $this->travel(8)->days();
    $this->artisan('projektrack:auth:prune-tokens')->assertSuccessful();
    // Back to today, so the session of the administrator is still valid.
    $this->travelBack();

    expect(userRow($person)['invitation_open'])->toBeTrue();
    $this->post("/admin/users/{$person->id}/invite")->assertRedirect('/admin/users');
    Notification::assertSentToTimes($person, InvitationLink::class, 2);
});

it('offers no new invitation once the person signed in', function () {
    $person = invitedPerson();
    $this->travel(8)->days();
    $this->artisan('projektrack:auth:prune-tokens')->assertSuccessful();
    // Back to today, so the session of the administrator is still valid.
    $this->travelBack();
    event(new Login('web', $person, false));

    expect(userRow($person)['invitation_open'])->toBeFalse();
    $this->post("/admin/users/{$person->id}/invite")->assertForbidden();
});

it('changes the name and address of a person, tells the old address and audits field names only', function () {
    $person = User::factory()->create(['name' => 'Old Name', 'email' => 'old@example.test']);
    app(RoleManager::class)->assign($person, manageRole('employee'));

    $this->put("/admin/users/{$person->id}", ['name' => 'New Name', 'email' => ' New@Example.test', 'roles' => [manageRole('employee')->id]])->assertSessionHasNoErrors();

    $person->refresh();
    expect($person->name)->toBe('New Name')->and($person->email)->toBe('new@example.test')->and($person->email_verified_at)->toBeNull();
    Notification::assertSentOnDemand(EmailWasChanged::class, fn ($n, $channels, $notifiable) => $notifiable->routes['mail'] === 'old@example.test');
    $entry = AuditEntry::query()->where('action', 'users.updated')->sole();
    expect($entry->contextData())->toBe(['fields' => ['name', 'email']]);
});

it('refuses an address another person has', function () {
    User::factory()->create(['email' => 'taken@example.test']);
    $person = User::factory()->create();
    app(RoleManager::class)->assign($person, manageRole('employee'));

    $this->put("/admin/users/{$person->id}", ['name' => 'X', 'email' => 'taken@example.test', 'roles' => [manageRole('employee')->id]])->assertSessionHasErrors('email');
});

it('keeps the roles only change working without name and address', function () {
    $person = User::factory()->create(['name' => 'Same']);
    app(RoleManager::class)->assign($person, manageRole('employee'));

    $this->put("/admin/users/{$person->id}", ['roles' => [manageRole('employee')->id, manageRole('project_lead')->id]])->assertSessionHasNoErrors();
    expect($person->refresh()->name)->toBe('Same');
});

it('sends a password link, never sets a password, and audits it', function () {
    $person = User::factory()->create();
    app(RoleManager::class)->assign($person, manageRole('employee'));
    $hash = $person->password;

    $this->post("/admin/users/{$person->id}/password-link")->assertRedirect('/admin/users');

    Notification::assertSentTo($person, ResetPasswordLink::class);
    expect($person->refresh()->password)->toBe($hash);
    expect(AuditEntry::query()->where('action', 'users.password_link_sent')->count())->toBe(1);
});

it('sends no password link to a deactivated person', function () {
    $person = User::factory()->create(['deactivated_at' => now()]);

    $this->post("/admin/users/{$person->id}/password-link")->assertForbidden();
    Notification::assertNothingSentTo($person);
});

it('deletes a person without data and audits it', function () {
    $person = invitedPerson();

    $this->delete("/admin/users/{$person->id}")->assertRedirect('/admin/users');

    expect(User::query()->whereKey($person->id)->exists())->toBeFalse();
    expect(AuditEntry::query()->where('action', 'users.deleted')->where('subject_id', $person->id)->count())->toBe(1);
});

it('never deletes the own account or a person out of reach', function () {
    $this->delete("/admin/users/{$this->admin->id}")->assertForbidden();

    $other = User::factory()->create();
    app(RoleManager::class)->assign($other, manageRole('admin'));
    $manager = User::factory()->withTwoFactor()->create();
    app(RoleManager::class)->assign($manager, manageRole('employee'));
    $this->actingAs($manager)->delete("/admin/users/{$other->id}")->assertForbidden();
    expect(User::query()->whereKey($other->id)->exists())->toBeTrue();
});
