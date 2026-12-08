<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Api\ApiTokens;
use App\Auth\TwoFactor\TwoFactorLoginRequest;
use App\Authorization\RoleManager;
use App\Models\AuditEntry;
use App\Models\Role;
use App\Models\SharedLink;
use App\Models\Tenant;
use App\Models\User;
use App\SharedLinks\SharedLinks;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;

/*
 * BL-033, BL-039: a leaver is deactivated. A deactivated user cannot sign in,
 * every session, token and shared link of the user ends, the data stays, and
 * the license does not count the user.
 */

beforeEach(function () {
    Notification::fake();
    $this->admin = User::factory()->withTwoFactor()->create(['locale' => 'en']);
    app(RoleManager::class)->assign($this->admin, Role::query()->where('key', 'admin')->firstOrFail());
    $this->leaver = User::factory()->create(['locale' => 'en']);
    app(RoleManager::class)->assign($this->leaver, Role::query()->where('key', 'employee')->firstOrFail());
});

function asAdmin(): void
{
    test()->actingAs(test()->admin)->withSession(['auth.password_confirmed_at' => time()]);
}

it('keeps a leaver out: no sign-in, no session, no token, no shared link', function () {
    // A session of the leaver on another device.
    $this->actingAs($this->leaver)->get('/dashboard')->assertOk();
    $session = $this->app['session']->all();
    $secret = app(ApiTokens::class)->create($this->leaver, 'leaver', ['projects:read'], 30)['secret'];
    $link = SharedLink::query()->create(['created_by' => $this->leaver->id, 'target_type' => 'fake_report', 'target_id' => (string) Str::ulid(), 'actions' => ['view'], 'token' => SharedLinks::hash('shl_'.str_repeat('a', 43)), 'expires_at' => now()->addDays(5)]);

    asAdmin();
    $this->post("/admin/users/{$this->leaver->id}/deactivate")->assertSessionHasNoErrors()->assertRedirect('/admin/users');

    expect($this->leaver->refresh()->deactivated_at)->not->toBeNull()
        ->and($link->refresh()->revoked_at)->not->toBeNull()
        ->and(AuditEntry::query()->where('action', 'users.deactivated')->count())->toBe(1);
    $this->get('/admin/users')->assertInertia(fn (AssertableInertia $p) => $p->where('users.data', fn ($rows): bool => collect($rows)->firstWhere('id', $this->leaver->id)['active'] === false));

    // The old session ends at the next request.
    auth()->logout();
    $this->actingAs($this->leaver)->withSession($session)->get('/dashboard')->assertRedirect('/login');
    $this->assertGuest();
    // The token is gone.
    $this->withToken($secret)->getJson('/api/v1/projects')->assertUnauthorized();
    // The right password signs nobody in.
    auth()->forgetGuards();
    $this->flushHeaders()->post(route('login.store'), ['email' => $this->leaver->email, 'password' => 'password'])->assertSessionHasErrors('email');
    $this->assertGuest();
});

it('refuses a token of a deactivated user, also one made after the deactivation', function () {
    $this->leaver->forceFill(['deactivated_at' => now()])->save();
    // Past the HTTP routes, for example from a console or a seeder.
    $secret = app(ApiTokens::class)->create($this->leaver, 'late', ['projects:read'], 30)['secret'];

    $this->withToken($secret)->getJson('/api/v1/projects')->assertUnauthorized();
});

it('ends a session at the next request even when the sessions were not ended', function () {
    $this->actingAs($this->leaver)->get('/dashboard')->assertOk();
    $session = $this->app['session']->all();
    // Deactivated past the controller: nothing called the end of the sessions.
    $this->leaver->forceFill(['deactivated_at' => now()])->save();

    auth()->forgetGuards();
    $this->actingAs($this->leaver)->withSession($session)->get('/dashboard')->assertRedirect('/login');
    $this->assertGuest();
});

it('signs nobody in with the remember-me cookie of a deactivated user', function () {
    $this->post(route('login.store'), ['email' => $this->leaver->email, 'password' => 'password', 'remember' => 'on']);
    $this->assertAuthenticatedAs($this->leaver);
    $recaller = auth()->guard('web')->getRecallerName();
    $cookie = $this->leaver->refresh()->id.'|'.$this->leaver->getRememberToken().'|'.$this->leaver->getAuthPassword();
    $this->leaver->forceFill(['deactivated_at' => now()])->save();

    auth()->forgetGuards();
    $this->app['session']->flush();
    $this->withCookie($recaller, $cookie)->get('/dashboard')->assertRedirect('/login');
    $this->assertGuest();
});

it('keeps the last administrator also against an actor holding every administrator permission', function () {
    $admin = Role::query()->where('key', 'admin')->firstOrFail();
    $custom = Role::factory()->create(['key' => 'deputy']);
    app(RoleManager::class)->grant($custom, $admin->permissionKeys());
    $deputy = User::factory()->withTwoFactor()->create();
    app(RoleManager::class)->assign($deputy, $custom);

    $this->actingAs($deputy)->withSession(['auth.password_confirmed_at' => time()]);
    $this->post("/admin/users/{$this->admin->id}/deactivate")->assertSessionHasErrors(['user' => __('core:users.last_admin')]);
    expect($this->admin->refresh()->deactivated_at)->toBeNull()
        ->and(AuditEntry::query()->where('action', 'users.deactivated')->count())->toBe(0);
});

it('ends a two-factor challenge that was started before the deactivation', function () {
    $leaver = User::factory()->withTwoFactor()->create();
    $codes = $leaver->recoveryCodes();
    $challenge = ['login.id' => $leaver->id, 'login.remember' => false, TwoFactorLoginRequest::STARTED => now()->getTimestamp()];
    $leaver->forceFill(['deactivated_at' => now()])->save();

    $this->withSession($challenge)->get('/two-factor-challenge')->assertRedirect('/login');
    // Answered as an expired challenge.
    $this->withSession($challenge)->post('/two-factor-challenge', ['recovery_code' => 'recovery-code-1'])->assertRedirect('/two-factor-challenge');
    $this->assertGuest();
    expect($leaver->refresh()->recoveryCodes())->toBe($codes)->not->toBe([]);
});

it('sends a deactivated user no reset link and answers as for an unknown address', function () {
    $this->leaver->forceFill(['deactivated_at' => now()])->save();

    $unknown = $this->from('/forgot-password')->post(route('password.email'), ['email' => 'nobody@example.test']);
    $leaver = $this->from('/forgot-password')->post(route('password.email'), ['email' => $this->leaver->email]);

    expect($leaver->getStatusCode())->toBe($unknown->getStatusCode())
        ->and($leaver->headers->get('Location'))->toBe($unknown->headers->get('Location'))
        ->and(session('status'))->toBe(__('core:passwords.sent'));
    Notification::assertNothingSent();
    expect(DB::table('password_reset_tokens')->count())->toBe(0);
});

it('lets a reactivated user sign in again and keeps the data', function () {
    asAdmin();
    $this->post("/admin/users/{$this->leaver->id}/deactivate")->assertSessionHasNoErrors();
    $this->post("/admin/users/{$this->leaver->id}/reactivate")->assertSessionHasNoErrors();
    expect($this->leaver->refresh()->deactivated_at)->toBeNull()
        ->and(AuditEntry::query()->where('action', 'users.reactivated')->count())->toBe(1);

    auth()->logout();
    $this->post(route('login.store'), ['email' => $this->leaver->email, 'password' => 'password']);
    $this->assertAuthenticatedAs($this->leaver);
});

it('does not count deactivated users for the license', function () {
    $count = fn (): int => User::query()->where('user_type', $this->leaver->user_type->value)->whereNull('deactivated_at')->count();
    $before = $count();
    asAdmin();
    $this->post("/admin/users/{$this->leaver->id}/deactivate")->assertSessionHasNoErrors();
    config(['doctor.operator_tenant' => $this->tenant->slug]);
    app(RoleManager::class)->grant(Role::query()->where('key', 'admin')->firstOrFail(), ['core.license.manage']);

    $this->get('/admin/license')->assertInertia(fn (AssertableInertia $p) => $p->where("used.{$this->leaver->user_type->value}", $before - 1));
});

it('refuses the own account, the last administrator, more than the actor holds and other tenants', function () {
    asAdmin();
    $this->post("/admin/users/{$this->admin->id}/deactivate")->assertForbidden();

    $other = User::factory()->withTwoFactor()->create();
    app(RoleManager::class)->assign($other, Role::query()->where('key', 'admin')->firstOrFail());
    $this->post("/admin/users/{$other->id}/deactivate")->assertSessionHasNoErrors();
    // The deactivated administrator no longer counts as one.
    $this->actingAs($other);
    expect(app(RoleManager::class)->isOnlyAdministrator($this->admin))->toBeTrue();

    $role = Role::query()->where('key', 'project_lead')->firstOrFail();
    app(RoleManager::class)->grant($role, ['core.users.manage']);
    $lead = User::factory()->withTwoFactor()->create();
    app(RoleManager::class)->assign($lead, $role);
    $this->actingAs($lead)->withSession(['auth.password_confirmed_at' => time()]);
    $this->post("/admin/users/{$this->admin->id}/deactivate")->assertForbidden();
    $this->post("/admin/users/{$this->leaver->id}/deactivate")->assertSessionHasNoErrors();

    $foreign = app(TenantContext::class)->run(Tenant::factory()->create(), fn () => User::factory()->create());
    $this->post("/admin/users/{$foreign->id}/deactivate")->assertNotFound();
    expect($this->admin->refresh()->deactivated_at)->toBeNull()
        ->and(app(TenantContext::class)->run(Tenant::query()->findOrFail($foreign->tenant_id), fn () => User::query()->findOrFail($foreign->id)->deactivated_at))->toBeNull();
});

it('needs the permission and a fresh password', function () {
    $this->actingAs($this->leaver)->post("/admin/users/{$this->admin->id}/deactivate")->assertForbidden();
    $this->actingAs($this->admin)->post("/admin/users/{$this->leaver->id}/deactivate")->assertRedirect('/user/confirm-password');
    expect($this->leaver->refresh()->deactivated_at)->toBeNull();
});
