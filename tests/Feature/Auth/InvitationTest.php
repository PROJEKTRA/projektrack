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
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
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
    $this->travel(2)->minutes();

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

it('ends an open invitation once the password is set another way, changed, or the address changes (SEC-40)', function () {
    [$person, $token] = invited();
    auth()->logout();
    $this->post(route('password.email'), ['email' => $person->email]);
    $reset = '';
    Notification::assertSentTo($person, ResetPasswordLink::class, function (ResetPasswordLink $mail) use (&$reset): bool {
        $reset = $mail->token;

        return true;
    });
    setPassword($person, $reset, invite: false)->assertSessionHasNoErrors();
    setPassword($person, $token)->assertSessionHasErrors('email');

    $this->actingAs($this->admin)->withSession(['auth.password_confirmed_at' => time()]);
    [$other, $second] = invited('other@example.test');
    $other->forceFill(['password' => 'another quiet river at dawn'])->save();
    setPassword($other, $second)->assertSessionHasErrors('email');

    $this->actingAs($this->admin)->withSession(['auth.password_confirmed_at' => time()]);
    [$third] = invited('third@example.test');
    $third->forceFill(['email' => 'moved@example.test'])->save();
    expect(DB::table('invitation_tokens')->whereIn('email', ['third@example.test', 'moved@example.test'])->count())->toBe(0);
});

it('sends an invitation again only while it is not used (SEC-39)', function () {
    [$person, $token] = invited();
    setPassword($person, $token)->assertSessionHasNoErrors();
    Notification::fake();

    $this->actingAs($this->admin)->withSession(['auth.password_confirmed_at' => time()])->post("/admin/users/{$person->id}/invite")->assertForbidden();
    $colleague = User::factory()->create();
    $this->post("/admin/users/{$colleague->id}/invite")->assertForbidden();
    Notification::assertNothingSent();
});

it('ends an open invitation of a deactivated person, and a deactivated person sets no password (SEC-41)', function () {
    [$person, $token] = invited();
    $hash = $person->password;
    $this->post("/admin/users/{$person->id}/deactivate")->assertSessionHasNoErrors();

    expect(DB::table('invitation_tokens')->where('email', $person->email)->count())->toBe(0);
    setPassword($person, $token)->assertSessionHasErrors('email');
    expect($person->refresh()->password)->toBe($hash);

    // Also with a reset token made before (the broker refuses none by itself).
    $person->forceFill(['deactivated_at' => null])->saveQuietly();
    $reset = Password::broker()->createToken($person);
    $person->forceFill(['deactivated_at' => now()])->saveQuietly();
    setPassword($person, $reset, invite: false)->assertSessionHasErrors('email');
    expect($person->refresh()->password)->toBe($hash);
});

it('sends one invitation a minute per person (SEC-42)', function () {
    [$person] = invited();
    Notification::fake();
    DB::table('invitation_tokens')->update(['created_at' => now()->subMinutes(2)]);

    $this->actingAs($this->admin)->withSession(['auth.password_confirmed_at' => time()])->post("/admin/users/{$person->id}/invite")->assertSessionHasNoErrors();
    $this->post("/admin/users/{$person->id}/invite")->assertSessionHasNoErrors();
    Notification::assertSentToTimes($person, InvitationLink::class, 1);
});

it('audits an accepted invitation apart from a password reset, and whether an invitation went out again (SEC-43)', function () {
    [$person, $token] = invited();
    Notification::fake();
    DB::table('invitation_tokens')->update(['created_at' => now()->subMinutes(2)]);
    $this->post("/admin/users/{$person->id}/invite");
    expect(AuditEntry::query()->where('action', 'users.invited_again')->sole()->contextData())->toBe(['sent' => true]);
    $token = '';
    Notification::assertSentTo($person, InvitationLink::class, function (InvitationLink $mail) use (&$token): bool {
        $token = $mail->token;

        return true;
    });

    setPassword($person, $token)->assertSessionHasNoErrors();
    expect(AuditEntry::query()->where('action', 'users.invitation_accepted')->count())->toBe(1)
        ->and(AuditEntry::query()->where('action', 'auth.password_reset')->count())->toBe(0);
});

it('deletes expired invitation and reset tokens every day (SEC-44)', function () {
    [$fresh] = invited();
    [$old] = invited('old@example.test');
    DB::table('invitation_tokens')->where('email', 'old@example.test')->update(['created_at' => now()->subDays(8)]);
    Password::broker()->createToken($fresh);
    DB::table('password_reset_tokens')->update(['created_at' => now()->subHours(2)]);

    $this->artisan('projektrack:auth:prune-tokens')->assertSuccessful();
    expect(DB::table('invitation_tokens')->pluck('email')->all())->toBe(['new@example.test'])
        ->and(DB::table('password_reset_tokens')->count())->toBe(0);
});

it('asks for the rights behind the roles once, however many roles the company has', function () {
    $asked = 0;
    DB::listen(function ($query) use (&$asked): void {
        $asked += str_contains($query->sql, 'role_permissions') ? 1 : 0;
    });
    $look = function () use (&$asked): int {
        app()->forgetScopedInstances();
        $asked = 0;
        $this->get('/admin/users')->assertOk();

        return $asked;
    };
    $few = $look();
    foreach (range(1, 8) as $n) {
        app(RoleManager::class)->grant(Role::query()->create(['key' => "extra_{$n}", 'is_portal' => false]), ['core.users.manage']);
    }
    expect($look())->toBe($few);
});
