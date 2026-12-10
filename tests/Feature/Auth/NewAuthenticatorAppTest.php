<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Auth\LoginThrottle;
use App\Auth\Sessions;
use App\Auth\TwoFactor\NewAuthenticatorApp;
use App\Auth\TwoFactor\RecoveryCodes;
use App\Auth\TwoFactor\ResetTwoFactor;
use App\Authorization\RoleManager;
use App\Models\AuditEntry;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Notifications\TwoFactorAppReplaced;
use App\Notifications\TwoFactorWasReset;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\Notification;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use PragmaRX\Google2FA\Google2FA;

/*
 * Setting up, changing and removing the authenticator app: each needs the
 * password or a code in the request itself (SEC-61), codes work once and
 * cannot be guessed (SEC-62, SEC-63), and a lost phone is replaced without
 * another administrator (BL-077).
 */

const OLD_APP = 'JBSWY3DPEHPK3PXP';

function enrolledAdmin(): User
{
    $admin = User::factory()->withTwoFactor()->create(['two_factor_secret' => encrypt(OLD_APP)]);
    app(RoleManager::class)->assign($admin, Role::query()->where('key', 'admin')->firstOrFail());

    return $admin->refresh();
}

/** @return array<string, mixed> */
function recentlyConfirmed(User $user): array
{
    return ['auth.password_confirmed_at' => time(), Sessions::VERSION => $user->session_version, Sessions::STARTED => time()];
}

function otp(string $secret, int $steps = 0): string
{
    $engine = new Google2FA;

    return $engine->oathTotp($secret, $engine->getTimestamp() + $steps);
}

describe('a recent confirmation alone (SEC-61)', function () {
    it('does not set up an authenticator app', function () {
        $user = User::factory()->create();

        $this->actingAs($user)->withSession(recentlyConfirmed($user))
            ->post(route('two-factor.enable'))->assertSessionHasErrors('current_password');
        $this->post(route('two-factor.enable'), ['current_password' => 'wrong'])->assertSessionHasErrors('current_password');
        // The typed password never waits in the session as old input.
        expect(json_encode(session()->all()))->not->toContain('wrong');
        expect($user->refresh()->two_factor_secret)->toBeNull();

        $this->post(route('two-factor.enable'), ['current_password' => 'password'])->assertSessionHasNoErrors();
        expect($user->refresh()->two_factor_secret)->not->toBeNull();
        $this->getJson(route('two-factor.secret-key'))->assertOk();
    });

    it('does not finish a setup someone started earlier and left', function () {
        // Started in another session, never confirmed: the secret stays with the account.
        $user = User::factory()->create(['two_factor_secret' => encrypt(OLD_APP)]);

        $this->actingAs($user)->withSession(recentlyConfirmed($user));
        $this->getJson(route('two-factor.secret-key'))->assertForbidden();
        $this->getJson(route('two-factor.qr-code'))->assertForbidden();
        $this->post(route('two-factor.confirm'), ['code' => otp(OLD_APP)])->assertForbidden();
        expect($user->refresh()->hasEnabledTwoFactorAuthentication())->toBeFalse();

        // Starting again makes a new secret, so one read before is worth nothing.
        $this->post(route('two-factor.enable'), ['current_password' => 'password'])->assertSessionHasNoErrors();
        expect(decrypt((string) $user->refresh()->two_factor_secret))->not->toBe(OLD_APP);

        $this->travel(601)->seconds();
        $this->getJson(route('two-factor.secret-key'))->assertForbidden();
    });

    it('does not switch two-factor off', function () {
        $user = User::factory()->withTwoFactor()->create();

        $this->actingAs($user)->withSession(recentlyConfirmed($user))
            ->delete(route('two-factor.disable'))->assertSessionHasErrors('code');
        $this->delete(route('two-factor.disable'), ['code' => 'password'])->assertSessionHasErrors('code');
        expect($user->refresh()->hasEnabledTwoFactorAuthentication())->toBeTrue();

        $this->delete(route('two-factor.disable'), ['code' => 'recovery-code-1'])->assertSessionHasNoErrors();
        expect($user->refresh()->hasEnabledTwoFactorAuthentication())->toBeFalse();
    });
});

it('offers no guessing of codes once the app is confirmed (SEC-62)', function () {
    $admin = enrolledAdmin();

    $this->actingAs($admin)->withSession(recentlyConfirmed($admin))
        ->post(route('two-factor.confirm'), ['code' => otp(OLD_APP)])->assertForbidden();
});

it('accepts every code of the authenticator app once, also from a phone with a fast clock (SEC-63)', function (int $steps) {
    $this->freezeTime();
    $provider = app(TwoFactorAuthenticationProvider::class);
    $code = otp(OLD_APP, $steps);

    expect($provider->verify(OLD_APP, $code))->toBeTrue()
        ->and($provider->verify(OLD_APP, $code))->toBeFalse()
        // The same digits of another person are theirs.
        ->and($provider->verify(OLD_APP, '000000x'))->toBeFalse();
})->with([-1, 0, 1]);

describe('new authenticator app (BL-077)', function () {
    it('replaces the app of the only administrator with a recovery code', function () {
        Notification::fake();
        $admin = enrolledAdmin();
        $version = $admin->session_version;

        $this->actingAs($admin)->withSession(recentlyConfirmed($admin))
            ->post(route('two-factor.new-app.store'), ['code' => 'recovery-code-1'])->assertSessionHasNoErrors();

        // Nothing changes until the new app has proved itself.
        expect(decrypt((string) $admin->refresh()->two_factor_secret))->toBe(OLD_APP);

        $setup = $this->getJson(route('two-factor.new-app.show'))->assertOk()->assertHeader('Cache-Control', 'no-store, private')->json();
        expect($setup['svg'])->toContain('<svg')->and($setup['secretKey'])->toHaveLength(32)->not->toBe(OLD_APP);

        $this->put(route('two-factor.new-app.update'), ['code' => otp(OLD_APP)])->assertSessionHasErrorsIn('confirmTwoFactorAuthentication', 'code');
        expect(decrypt((string) $admin->refresh()->two_factor_secret))->toBe(OLD_APP);

        $this->put(route('two-factor.new-app.update'), ['code' => otp($setup['secretKey'])])->assertSessionHasNoErrors()
            ->assertSessionMissing(NewAuthenticatorApp::SESSION_KEY)
            ->assertSessionHas(Sessions::VERSION, $version + 1);

        $admin->refresh();
        expect(decrypt((string) $admin->two_factor_secret))->toBe($setup['secretKey'])
            ->and($admin->hasEnabledTwoFactorAuthentication())->toBeTrue()
            ->and($admin->session_version)->toBe($version + 1)
            ->and($admin->recoveryCodes())->toHaveCount(RecoveryCodes::COUNT);

        // The new recovery codes are shown once; the setup key never again.
        $this->getJson(route('two-factor.recovery-codes'))->assertOk()->assertJsonCount(RecoveryCodes::COUNT);
        $this->getJson(route('two-factor.new-app.show'))->assertNotFound();
        $this->get('/dashboard')->assertOk();

        Notification::assertSentTo($admin, TwoFactorAppReplaced::class);
        expect(AuditEntry::query()->where('action', 'auth.two_factor_replaced')->exists())->toBeTrue();
    });

    it('needs a code in the request, not only a recent confirmation', function () {
        $admin = enrolledAdmin();

        $this->actingAs($admin)->withSession(recentlyConfirmed($admin))
            ->post(route('two-factor.new-app.store'))->assertSessionHasErrors('code');
        $this->post(route('two-factor.new-app.store'), ['code' => 'password'])->assertSessionHasErrors('code');

        $this->getJson(route('two-factor.new-app.show'))->assertNotFound();
        $this->putJson(route('two-factor.new-app.update'), ['code' => '123456'])->assertNotFound();
    });

    it('forgets a started change after ten minutes', function () {
        $admin = enrolledAdmin();

        $this->actingAs($admin)->withSession(recentlyConfirmed($admin))
            ->post(route('two-factor.new-app.store'), ['code' => otp(OLD_APP)])->assertSessionHasNoErrors();
        $this->getJson(route('two-factor.new-app.show'))->assertOk();

        $this->travel(601)->seconds();
        $this->getJson(route('two-factor.new-app.show'))->assertNotFound();
    });

    it('is not offered to users without two-factor authentication', function () {
        $user = User::factory()->create();

        $this->actingAs($user)->withSession(recentlyConfirmed($user))
            ->post(route('two-factor.new-app.store'), ['code' => 'password'])->assertForbidden();
    });

    it('drops a started change when the app was removed or changed meanwhile', function () {
        $admin = enrolledAdmin();

        $this->actingAs($admin)->withSession(recentlyConfirmed($admin))
            ->post(route('two-factor.new-app.store'), ['code' => otp(OLD_APP)])->assertSessionHasNoErrors();
        $admin->forceFill(['two_factor_secret' => encrypt('KRSXG5DDOJQXOZBA')])->save();

        $this->putJson(route('two-factor.new-app.update'), ['code' => '123456'])->assertNotFound();
    });
});

it('does not undo a reset made while the new app is being confirmed (SEC-64)', function () {
    Notification::fake();
    $admin = enrolledAdmin();
    $session = app('session.store');
    $newApp = app(NewAuthenticatorApp::class);
    $newApp->start($admin, $session);
    $secret = (string) $newApp->secret($admin, $session);

    // Another request resets the account after this one has read the user.
    app(ResetTwoFactor::class)(User::query()->findOrFail($admin->id), null);

    expect($newApp->confirm($admin, $session, $secret, otp($secret)))->toBeFalse()
        ->and(User::query()->findOrFail($admin->id)->two_factor_secret)->toBeNull();
    Notification::assertNotSentTo($admin, TwoFactorAppReplaced::class);
});

describe('projektrack:auth:reset-two-factor (BL-077)', function () {
    it('removes the setup for the operator, audited and announced', function () {
        Notification::fake();
        $admin = enrolledAdmin();
        app(LoginThrottle::class)->failed($admin->email);

        $this->artisan('projektrack:auth:reset-two-factor', ['tenant' => app(TenantContext::class)->current()->slug, 'email' => mb_strtoupper($admin->email)])
            ->assertSuccessful();

        expect($admin->refresh()->two_factor_secret)->toBeNull()
            ->and($admin->two_factor_confirmed_at)->toBeNull()
            ->and($admin->recoveryCodes())->toBe([]);
        Notification::assertSentTo($admin, TwoFactorWasReset::class);

        $entry = AuditEntry::query()->where('action', 'auth.two_factor_reset')->firstOrFail();
        expect($entry->actor_id)->toBeNull();
    });

    it('changes nothing for an unknown tenant or address', function () {
        $admin = enrolledAdmin();
        $slug = app(TenantContext::class)->current()->slug;
        $other = Tenant::factory()->create();

        $this->artisan('projektrack:auth:reset-two-factor', ['tenant' => 'nobody', 'email' => $admin->email])->assertFailed();
        $this->artisan('projektrack:auth:reset-two-factor', ['tenant' => $slug, 'email' => 'nobody@example.test'])->assertFailed();
        $this->artisan('projektrack:auth:reset-two-factor', ['tenant' => $other->slug, 'email' => $admin->email])->assertFailed();

        expect($admin->refresh()->hasEnabledTwoFactorAuthentication())->toBeTrue();
    });
});
