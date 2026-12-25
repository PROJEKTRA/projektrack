<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Auth\LoginThrottle;
use App\Auth\Passkeys\Passkeys;
use App\Auth\Passkeys\UserPasskey;
use App\Auth\TwoFactor\TwoFactorReset;
use App\Models\AuditEntry;
use App\Models\Tenant;
use App\Models\User;
use Inertia\Testing\AssertableInertia;
use Tests\Support\SoftPasskey;

// S-1802: a passkey instead of password and code. The device is played by SoftPasskey.

/** Registers a passkey of the person who is signed in, as the page does it in two steps. */
function pkRegister(SoftPasskey $device, string $name = 'Work laptop'): mixed
{
    test()->post('/settings/passkeys/start', ['name' => $name])->assertSessionHasNoErrors()->assertRedirect();
    $options = session('inertia.flash_data')['passkey'];

    return test()->post('/settings/passkeys', ['credential' => $device->create($options)]);
}

function pkUser(): User
{
    $user = User::factory()->create();
    test()->actingAs($user)->withSession(['auth.password_confirmed_at' => now()->getTimestamp()]);

    return $user;
}

/** What a person nobody knows yet gets asked. */
function pkAsked(): array
{
    return test()->postJson('/passkey/options')->assertOk()->json();
}

function pkOut(): void
{
    auth()->logout();
    test()->flushSession();
}

it('registers a passkey and signs in with it, without password and code', function () {
    $user = User::factory()->withTwoFactor()->create();
    $this->actingAs($user)->withSession(['auth.password_confirmed_at' => now()->getTimestamp()]);
    $device = new SoftPasskey;
    pkRegister($device)->assertSessionHasNoErrors()->assertRedirect();
    $passkey = UserPasskey::query()->sole();
    expect($passkey->user_id)->toBe($user->id)->and($passkey->name)->toBe('Work laptop')->and($passkey->address)->toBe('localhost')->and($passkey->last_used_at)->toBeNull();
    $this->get('/settings/security')->assertInertia(fn (AssertableInertia $p) => $p->has('passkeys', 1)->where('passkeys.0.name', 'Work laptop')->missing('passkeys.0.credential'));

    pkOut();
    $before = session()->getId();
    $options = pkAsked();
    expect($options['allowCredentials'] ?? [])->toBe([])->and($options['userVerification'])->toBe('required');
    $this->post('/passkey', ['credential' => $device->get($options)])->assertSessionHasNoErrors()->assertRedirect('/dashboard');
    $this->assertAuthenticatedAs($user);
    expect(session()->getId())->not->toBe($before)->and($passkey->refresh()->last_used_at)->not->toBeNull();
    expect(AuditEntry::query()->whereIn('action', ['auth.passkey_registered', 'auth.passkey_used', 'auth.login'])->pluck('action')->sort()->values()->all())->toBe(['auth.login', 'auth.passkey_registered', 'auth.passkey_used']);
    // The key of the device is in no entry.
    expect(AuditEntry::query()->where('action', 'auth.passkey_registered')->sole()->contextData())->toEqual(['name' => 'Work laptop', 'address' => 'localhost']);
});

it('asks for a fresh confirmation before one is made', function () {
    $this->answersConfirmations = false;
    $this->actingAs(User::factory()->create())->withSession(['auth.password_confirmed_at' => now()->getTimestamp()]);
    $this->from('/settings/security')->post('/settings/passkeys/start', ['name' => 'X'], ['X-Inertia' => 'true'])->assertSessionHasErrors('confirmation');
    // Without the first step there is no question to answer.
    $this->post('/settings/passkeys', ['credential' => (new SoftPasskey)->create(['user' => ['id' => 'eA'], 'rp' => ['id' => 'localhost'], 'challenge' => 'eA'])])->assertSessionHasErrors('credential');
    expect(UserPasskey::query()->count())->toBe(0);
});

it('takes an answer once, in time and only for what was asked', function () {
    $user = pkUser();
    $device = new SoftPasskey;
    pkRegister($device);
    pkOut();
    $answer = $device->get(pkAsked());
    $this->post('/passkey', ['credential' => $answer])->assertRedirect('/dashboard');
    auth()->logout();
    // The same answer again: the question is gone, also when a copy of the session still has it.
    $this->post('/passkey', ['credential' => $answer])->assertSessionHasErrors('credential');
    pkAsked();
    $this->post('/passkey', ['credential' => $answer])->assertSessionHasErrors('credential');
    // Too late.
    $late = $device->get(pkAsked());
    $this->travel(Passkeys::MINUTES + 1)->minutes();
    $this->post('/passkey', ['credential' => $late])->assertSessionHasErrors('credential');
    $this->assertGuest();
    // The answer to a sign-in confirms nothing.
    $question = pkAsked();
    $this->actingAs($user)->post('/user/confirm-passkey', ['credential' => $device->get($question)])->assertSessionHasErrors('credential');
    expect(session('auth.password_confirmed_at'))->toBeNull();
});

it('refuses with the same words whatever is wrong', function (Closure $break) {
    $user = pkUser();
    $device = new SoftPasskey;
    pkRegister($device);
    pkOut();
    $credential = $break($device, $user, pkAsked());
    $this->post('/passkey', ['credential' => $credential])->assertSessionHasErrors(['credential' => __('core:passkeys.failed')]);
    $this->assertGuest();
    expect(AuditEntry::query()->where('action', 'auth.login_failed')->count())->toBe(1);
})->with([
    'a passkey nobody has' => [fn (SoftPasskey $d, User $u, array $q) => (function () use ($q) {
        $other = new SoftPasskey;
        $other->create(['user' => ['id' => 'eA'], 'rp' => ['id' => 'localhost'], 'challenge' => 'eA']);

        return $other->get($q);
    })()],
    'the person was not checked' => [function (SoftPasskey $d, User $u, array $q) {
        $d->checked = false;

        return $d->get($q);
    }],
    'the page of somebody else' => [function (SoftPasskey $d, User $u, array $q) {
        $d->origin = 'https://projektrack.example';

        return $d->get($q);
    }],
    'another question' => [fn (SoftPasskey $d, User $u, array $q) => $d->get(['challenge' => 'AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA'] + $q)],
    'a copy of the device' => [function (SoftPasskey $d, User $u, array $q) {
        UserPasskey::query()->sole()->update(['credential' => ['counter' => 99] + UserPasskey::query()->sole()->credential]);

        return $d->get($q);
    }],
    'a deactivated person' => [function (SoftPasskey $d, User $u, array $q) {
        $u->forceFill(['deactivated_at' => now()])->save();

        return $d->get($q);
    }],
    'no answer at all' => [fn (SoftPasskey $d, User $u, array $q) => ['id' => 'x']],
]);

it('works only at the address and in the company it was made for', function () {
    pkUser();
    $device = new SoftPasskey;
    pkRegister($device);
    pkOut();
    UserPasskey::query()->sole()->update(['address' => 'other.localhost']);
    $this->post('/passkey', ['credential' => $device->get(pkAsked())])->assertSessionHasErrors('credential');
    UserPasskey::query()->sole()->update(['address' => 'localhost']);
    $foreign = Tenant::factory()->create();
    UserPasskey::query()->toBase()->update(['tenant_id' => $foreign->id]);
    $this->post('/passkey', ['credential' => $device->get(pkAsked())])->assertSessionHasErrors('credential');
    $this->assertGuest();
});

it('counts for the lock of the account and obeys it', function () {
    $user = pkUser();
    $device = new SoftPasskey;
    pkRegister($device);
    pkOut();
    $device->checked = false;
    foreach (range(1, LoginThrottle::ATTEMPTS) as $ignored) {
        $this->post('/passkey', ['credential' => $device->get(pkAsked())])->assertSessionHasErrors('credential');
    }
    $device->checked = true;
    $this->post('/passkey', ['credential' => $device->get(pkAsked())])->assertSessionHasErrors(['credential' => __('core:auth.locked', ['minutes' => 15])]);
    $this->assertGuest();
    expect(app(LoginThrottle::class)->accountLock($user->email))->toBeGreaterThan(0);
});

it('confirms who one is with a passkey of the own', function () {
    $user = pkUser();
    $device = new SoftPasskey;
    pkRegister($device);
    $stranger = new SoftPasskey;
    $this->actingAs(User::factory()->create())->withSession(['auth.password_confirmed_at' => now()->getTimestamp()]);
    pkRegister($stranger);

    pkOut();
    $this->actingAs($user);
    $this->post('/user/confirm-passkey', ['credential' => $stranger->get($this->postJson('/user/confirm-passkey/options')->json())])->assertSessionHasErrors('credential');
    expect(session('auth.password_confirmed_at'))->toBeNull();
    $options = $this->postJson('/user/confirm-passkey/options')->assertOk()->json();
    expect($options['allowCredentials'])->toHaveCount(1);
    $this->postJson('/user/confirm-passkey', ['credential' => $device->get($options)])->assertSuccessful();
    $this->get('/settings/security')->assertOk();
    expect(AuditEntry::query()->where('action', 'auth.identity_confirmed')->latest('seq')->first()->contextData())->toEqual(['method' => 'passkey']);
});

it('lets a person rename and remove only their own, and holds the limit', function () {
    pkUser();
    pkRegister(new SoftPasskey);
    $theirs = UserPasskey::query()->sole();
    $user = pkUser();
    $device = new SoftPasskey;
    pkRegister($device);
    $mine = UserPasskey::query()->where('user_id', $user->id)->sole();
    $this->put("/settings/passkeys/{$theirs->id}", ['name' => 'Mine'])->assertNotFound();
    $this->delete("/settings/passkeys/{$theirs->id}")->assertNotFound();
    $this->put("/settings/passkeys/{$mine->id}", ['name' => 'Phone'])->assertSessionHasNoErrors()->assertRedirect();
    expect($mine->refresh()->name)->toBe('Phone');
    // The same device twice.
    pkRegister($device)->assertSessionHasErrors('credential');
    foreach (range(2, Passkeys::LIMIT) as $n) {
        pkRegister(new SoftPasskey, "No {$n}")->assertSessionHasNoErrors();
    }
    $this->post('/settings/passkeys/start', ['name' => 'One more'])->assertSessionHasErrors('name');
    $this->delete("/settings/passkeys/{$mine->id}")->assertSessionHasNoErrors()->assertRedirect();
    expect(UserPasskey::query()->whereKey($mine->id)->exists())->toBeFalse()
        ->and(AuditEntry::query()->where('action', 'auth.passkey_removed')->sole()->contextData())->toEqual(['name' => 'Phone', 'address' => 'localhost']);
    pkOut();
    $this->post('/passkey', ['credential' => $device->get(pkAsked())])->assertSessionHasErrors('credential');
});

it('forgets the passkeys when an administrator resets the second factor after a lost phone', function () {
    $user = pkUser();
    pkRegister(new SoftPasskey);
    event(new TwoFactorReset($user->tenant_id, $user->id, null));
    expect(UserPasskey::query()->count())->toBe(0);
});

it('keeps the question where an installation keeps the session, and what the page still has to say', function (string $url, bool $signedIn) {
    config(['session.driver' => 'database']);
    app()->forgetScopedInstances();
    if ($signedIn) {
        $this->actingAs(User::factory()->create());
    }
    $this->get($signedIn ? '/user/confirm-password' : '/login')->assertOk();
    $id = session()->getId();
    $this->withCredentials()->withCookie(config('session.cookie'), $id);
    session()->flash('status', 'still to be shown');
    session()->save();
    $this->postJson($url)->assertOk();

    // What storage holds, past the copy the request has in memory.
    $stored = clone session()->driver();
    $stored->flush();
    $stored->setId($id);
    $stored->start();
    expect($stored->get('passkey.question'))->toHaveKeys(['for', 'options'])->and($stored->get('status'))->toBe('still to be shown')
        ->and($stored->get('_flash.new'))->toBe([])->and($stored->get('_flash.old'))->toContain('status');
})->with([['/passkey/options', false], ['/user/confirm-passkey/options', true]]);
