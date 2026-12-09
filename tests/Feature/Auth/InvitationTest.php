<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Authorization\RoleManager;
use App\Models\AuditEntry;
use App\Models\Role;
use App\Models\User;
use App\Notifications\InvitationLink;
use App\Notifications\ResetPasswordLink;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;

/*
 * S-0931 (BL-071): an invitation of its own, valid for 7 days, instead of a
 * password reset mail of 60 minutes.
 */

beforeEach(function () {
    Notification::fake();
    $this->admin = User::factory()->withTwoFactor()->create(['name' => 'Ada Admin', 'locale' => 'en']);
    app(RoleManager::class)->assign($this->admin, Role::query()->where('key', 'admin')->firstOrFail());
    $this->actingAs($this->admin)->withSession(['auth.password_confirmed_at' => time()]);
});

/** Invites a person and returns them with the token of the mail. */
function invited(string $email = 'new@example.test'): array
{
    test()->post('/admin/users', ['name' => 'New Person', 'email' => $email, 'roles' => [Role::query()->where('key', 'employee')->firstOrFail()->id]])->assertSessionHasNoErrors();
    $person = User::query()->where('email', $email)->sole();
    $token = '';
    Notification::assertSentTo($person, InvitationLink::class, function (InvitationLink $mail) use (&$token): bool {
        $token = $mail->token;

        return true;
    });
    Notification::assertNotSentTo($person, ResetPasswordLink::class);

    return [$person, $token];
}

function setPassword(User $person, string $token, bool $invite = true): TestResponse
{
    auth()->logout();

    return test()->post(route('password.update'), [
        'token' => $token, 'email' => $person->email, 'password' => 'quiet river under amber light', 'password_confirmation' => 'quiet river under amber light',
        ...($invite ? ['invite' => '1'] : []),
    ]);
}

it('sends an invitation that names who invited, the roles and 7 days, with a link that opens the invitation', function () {
    [$person, $token] = invited();

    $mail = Notification::sent($person, InvitationLink::class)->first()->toMail($person);
    $text = implode(' ', [$mail->subject, ...$mail->introLines, ...$mail->outroLines]);
    // In the language of the company (bs) until the person chooses one.
    expect($text)->toContain('Ada Admin')->toContain('Zaposlenik')->toContain('7 dana')->not->toContain('ponovno postavljanje')
        ->and($mail->actionUrl)->toContain('invite=1')->toContain(urlencode($person->email));
});

it('keeps an invitation link valid for 7 days and only once', function () {
    [$person, $token] = invited();
    $this->travel(6)->days();
    auth()->logout();

    $this->get(route('password.reset', ['token' => $token, 'email' => $person->email, 'invite' => 1]))
        ->assertOk()->assertInertia(fn (AssertableInertia $page) => $page->where('expired', false)->where('invite', true));
    setPassword($person, $token)->assertSessionHasNoErrors();
    expect(Hash::check('quiet river under amber light', $person->refresh()->password))->toBeTrue();

    setPassword($person, $token)->assertSessionHasErrors('email');
});

it('refuses an invitation link after 7 days and offers a new invitation', function () {
    [$person, $token] = invited();
    $hash = $person->password;
    $this->travel(8)->days();
    auth()->logout();

    $this->get(route('password.reset', ['token' => $token, 'email' => $person->email, 'invite' => 1]))
        ->assertInertia(fn (AssertableInertia $page) => $page->where('expired', true)->where('token', ''));
    setPassword($person, $token)->assertSessionHasErrors('email');
    expect($person->refresh()->password)->toBe($hash);
});

it('keeps invitation and password reset tokens apart', function () {
    [$person, $token] = invited();

    // An invitation token is no reset token, and a reset link stays at 60 minutes.
    setPassword($person, $token, invite: false)->assertSessionHasErrors('email');
    $this->post(route('password.email'), ['email' => $person->email]);
    $reset = '';
    Notification::assertSentTo($person, ResetPasswordLink::class, function (ResetPasswordLink $mail) use (&$reset): bool {
        $reset = $mail->token;

        return ! $mail instanceof InvitationLink;
    });
    setPassword($person, $reset)->assertSessionHasErrors('email');
    $this->travel(61)->minutes();
    setPassword($person, $reset, invite: false)->assertSessionHasErrors('email');
    setPassword($person, $token)->assertSessionHasNoErrors();
});

it('sends an invitation again, audited, but not to a deactivated person', function () {
    [$person] = invited();
    Notification::fake();

    $this->actingAs($this->admin)->post("/admin/users/{$person->id}/invite")->assertSessionHasNoErrors()->assertRedirect('/admin/users');
    Notification::assertSentTo($person, InvitationLink::class);
    expect(AuditEntry::query()->where('action', 'users.invited_again')->count())->toBe(1);

    $person->forceFill(['deactivated_at' => now()])->save();
    Notification::fake();
    $this->post("/admin/users/{$person->id}/invite")->assertForbidden();
    Notification::assertNothingSent();
});

it('lets only who may manage users send an invitation again', function () {
    [$person] = invited();
    $employee = User::factory()->withTwoFactor()->create();
    app(RoleManager::class)->assign($employee, Role::query()->where('key', 'employee')->firstOrFail());

    $this->actingAs($employee)->withSession(['auth.password_confirmed_at' => time()])->post("/admin/users/{$person->id}/invite")->assertForbidden();
});
