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
use App\Notifications\PasswordWasSet;
use App\Notifications\ResetPasswordLink;
use App\Users\People;
use Illuminate\Auth\Events\Login;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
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

it('sets a temporary password, activates an invited person at once and audits it without the password (QA-62)', function () {
    $person = invitedPerson();
    $version = $person->session_version;

    $this->post("/admin/users/{$person->id}/password", ['password' => 'Temporary-Pass-2026!', 'password_confirmation' => 'Temporary-Pass-2026!'])
        ->assertSessionHasNoErrors()->assertRedirect('/admin/users');

    $person->refresh();
    expect(Hash::check('Temporary-Pass-2026!', $person->password))->toBeTrue()
        ->and($person->must_change_password)->toBeTrue()
        ->and($person->email_verified_at)->not->toBeNull()
        ->and($person->session_version)->toBeGreaterThan($version);
    // The invitation is used up: no link left, no "invite again".
    expect(DB::table('invitation_tokens')->where('email', $person->email)->exists())->toBeFalse();
    expect(userRow($person)['invitation_open'])->toBeFalse();
    $entry = AuditEntry::query()->where('action', 'users.password_set')->sole();
    expect($entry->subject_id)->toBe($person->id)->and($entry->contextData())->toBe([]);
});

it('makes the person choose an own password at the first sign-in (QA-62)', function () {
    $person = invitedPerson();
    $this->post("/admin/users/{$person->id}/password", ['password' => 'Temporary-Pass-2026!', 'password_confirmation' => 'Temporary-Pass-2026!']);
    $this->post('/logout');

    $this->post('/login', ['email' => $person->email, 'password' => 'Temporary-Pass-2026!']);
    $this->assertAuthenticatedAs($person);
    $this->withSession(['auth.password_confirmed_at' => time()]);
    $this->get('/dashboard')->assertRedirect('/settings/security');
    $this->get('/settings/security')->assertOk()
        ->assertInertia(fn (AssertableInertia $p) => $p->where('passwordChangeRequired', __('core:settings.security.password.change_required')));

    $this->put('/settings/password', ['current_password' => 'Temporary-Pass-2026!', 'password' => 'Own-Better-Pass-2026!', 'password_confirmation' => 'Own-Better-Pass-2026!'])
        ->assertSessionHasNoErrors();
    expect($person->refresh()->must_change_password)->toBeFalse();
    // Then the own data, once (S-1790).
    $this->get('/dashboard')->assertRedirect('/start');
    $this->post('/start/skip');
    $this->get('/dashboard')->assertOk();
});

it('tells the person by mail that an administrator set their password (QA-62)', function () {
    $person = invitedPerson();
    $this->post("/admin/users/{$person->id}/password", ['password' => 'Temporary-Pass-2026!', 'password_confirmation' => 'Temporary-Pass-2026!']);

    Notification::assertSentTo($person, PasswordWasSet::class);
});

it('keeps an unconfirmed address unconfirmed for an account in use (QA-62)', function () {
    $person = User::factory()->create(['email_verified_at' => null]);
    app(RoleManager::class)->assign($person, manageRole('employee'));
    event(new Login('web', $person, false));

    $this->post("/admin/users/{$person->id}/password", ['password' => 'Temporary-Pass-2026!', 'password_confirmation' => 'Temporary-Pass-2026!'])->assertSessionHasNoErrors();
    expect($person->refresh()->email_verified_at)->toBeNull();
});

it('refuses to keep the temporary password as the own one (QA-62)', function () {
    $person = invitedPerson();
    $this->post("/admin/users/{$person->id}/password", ['password' => 'Temporary-Pass-2026!', 'password_confirmation' => 'Temporary-Pass-2026!']);
    $this->post('/logout');
    $this->post('/login', ['email' => $person->email, 'password' => 'Temporary-Pass-2026!']);
    $this->withSession(['auth.password_confirmed_at' => time()]);

    $this->put('/settings/password', ['current_password' => 'Temporary-Pass-2026!', 'password' => 'Temporary-Pass-2026!', 'password_confirmation' => 'Temporary-Pass-2026!'])
        ->assertSessionHasErrors('password');
    expect($person->refresh()->must_change_password)->toBeTrue();

    $this->post('/logout');
    $token = Password::broker('users')->createToken($person);
    $this->post('/reset-password', ['token' => $token, 'email' => $person->email, 'password' => 'Temporary-Pass-2026!', 'password_confirmation' => 'Temporary-Pass-2026!'])
        ->assertSessionHasErrors('password');
    expect($person->refresh()->must_change_password)->toBeTrue();
});

it('refuses a weak or unconfirmed password, the own account and a deactivated person (QA-62)', function () {
    $person = invitedPerson();
    $this->post("/admin/users/{$person->id}/password", ['password' => 'short', 'password_confirmation' => 'short'])->assertSessionHasErrors('password');
    $this->post("/admin/users/{$person->id}/password", ['password' => 'Temporary-Pass-2026!', 'password_confirmation' => 'other'])->assertSessionHasErrors('password');
    $this->post("/admin/users/{$this->admin->id}/password", ['password' => 'Temporary-Pass-2026!', 'password_confirmation' => 'Temporary-Pass-2026!'])->assertForbidden();
    $gone = User::factory()->create(['deactivated_at' => now()]);
    $this->post("/admin/users/{$gone->id}/password", ['password' => 'Temporary-Pass-2026!', 'password_confirmation' => 'Temporary-Pass-2026!'])->assertForbidden();
    expect(AuditEntry::query()->where('action', 'users.password_set')->count())->toBe(0);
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

it('changes nothing of the technical account: no role, no skill and no language', function () {
    $robot = User::factory()->create(['user_type' => 'service', 'deactivated_at' => now()]);
    $this->put("/admin/users/{$robot->id}", ['roles' => [manageRole('employee')->id]])->assertNotFound();
    $this->put("/admin/users/{$robot->id}", ['roles' => []])->assertNotFound();
    expect(fn () => app(People::class)->describe($this->admin, $robot->id, ['skills' => ['PHP']]))->toThrow(ModelNotFoundException::class)
        ->and($robot->refresh()->skills)->toBe([])->and(DB::table('user_roles')->where('user_id', $robot->id)->exists())->toBeFalse();
});
