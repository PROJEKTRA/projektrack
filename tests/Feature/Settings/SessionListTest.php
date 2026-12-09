<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Auth\Sessions;
use App\Models\AuditEntry;
use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Auth\Middleware\RequirePassword;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;

/*
 * BL-006: Settings > Security lists the own sessions and signs out one at a time.
 */

const CHROME_WINDOWS = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36';
const SAFARI_IPHONE = 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.1 Mobile/15E148 Safari/604.1';

beforeEach(function () {
    config(['session.driver' => 'database']);
    $this->user = User::factory()->create(['locale' => 'en']);
});

function otherSession(User $user, string $agent, string $ip, int $ago = 600): string
{
    $id = Str::random(40);
    DB::table('sessions')->insert(['id' => $id, 'user_id' => $user->id, 'ip_address' => $ip, 'user_agent' => $agent, 'payload' => '', 'last_activity' => now()->getTimestamp() - $ago]);

    return $id;
}

it('names a session with a subkey of the decoded application key, made for this purpose only (SEC-35)', function () {
    $appKey = config()->string('app.key');
    $raw = str_starts_with($appKey, 'base64:') ? (string) base64_decode(substr($appKey, 7), true) : $appKey;
    $subkey = hash_hmac('sha256', 'projektrack.session-list.v1', $raw, true);

    expect(app(Sessions::class)->key('abc'))->toBe(hash_hmac('sha256', 'session|abc', $subkey))
        ->and(app(Sessions::class)->key('abc'))->not->toBe(hash_hmac('sha256', 'session|abc', $appKey));
});

it('lists the own sessions with browser, system, shortened address, last activity and this device', function () {
    // The expected time is read after the request; a second turning over in between must not matter (QA-33).
    $this->freezeSecond();
    $phone = otherSession($this->user, SAFARI_IPHONE, '2001:db8:85a3:8d3:1319:8a2e:370:7348', 3600);
    $pc = otherSession($this->user, CHROME_WINDOWS, '203.0.113.47');
    $stranger = otherSession(User::factory()->create(), CHROME_WINDOWS, '198.51.100.9');

    $response = $this->actingAs($this->user)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->withHeader('User-Agent', CHROME_WINDOWS)
        ->get(route('security.edit'))
        ->assertOk();

    $response->assertInertia(fn (AssertableInertia $page) => $page
        ->component('settings/Security')
        ->has('sessions', 3)
        ->where('sessions.0.current', true)
        ->where('sessions.0.browser', 'Chrome')
        ->where('sessions.0.os', 'Windows')
        ->where('sessions.1.browser', 'Chrome')
        ->where('sessions.1.ip', '203.0.113.*')
        ->where('sessions.1.current', false)
        ->where('sessions.1.last_active_at', now()->subMinutes(10)->toIso8601ZuluString())
        ->where('sessions.2.browser', 'Safari')
        ->where('sessions.2.os', 'iOS')
        ->where('sessions.2.ip', '2001:db8:85a3::*')
        ->where('sessions.1.key', app(Sessions::class)->key($pc)));

    // Never a raw session id, nor the full address.
    $html = (string) $response->getContent();
    foreach ([$phone, $pc, $stranger, session()->getId(), '203.0.113.47', '198.51.100.9'] as $secret) {
        expect(str_contains($html, $secret))->toBeFalse("{$secret} is in the page");
    }
});

it('signs out one session only, audited, and the device cannot come back by remember me', function () {
    $pc = otherSession($this->user, CHROME_WINDOWS, '203.0.113.47');
    $phone = otherSession($this->user, SAFARI_IPHONE, '203.0.113.48');
    $remember = $this->user->remember_token;

    $this->actingAs($this->user)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->from('/settings/security')
        ->delete('/settings/sessions/'.app(Sessions::class)->key($pc))
        ->assertRedirect('/settings/security');

    expect(DB::table('sessions')->where('id', $pc)->exists())->toBeFalse()
        ->and(DB::table('sessions')->where('id', $phone)->exists())->toBeTrue()
        ->and($this->user->refresh()->remember_token)->not->toBe($remember)
        ->and(AuditEntry::query()->where('action', 'auth.session_ended')->sole()->contextData())->toBe([]);
    // The current session goes on.
    $this->get('/dashboard')->assertOk();
});

it('never ends the session of another user or tenant, nor the current one', function () {
    $stranger = otherSession(User::factory()->create(), CHROME_WINDOWS, '198.51.100.9');
    $other = Tenant::factory()->withDomain('other.test')->create();
    $foreignUser = app(TenantContext::class)->run($other, fn () => User::factory()->create());
    $foreign = otherSession($foreignUser, CHROME_WINDOWS, '198.51.100.10');
    $mine = otherSession($this->user, CHROME_WINDOWS, '203.0.113.47');

    $this->actingAs($this->user)->withSession(['auth.password_confirmed_at' => time()]);
    $this->delete('/settings/sessions/'.app(Sessions::class)->key($stranger))->assertNotFound();
    $this->delete('/settings/sessions/'.app(Sessions::class)->key($foreign))->assertNotFound();
    $this->delete('/settings/sessions/'.app(Sessions::class)->key(session()->getId()))->assertNotFound();
    $this->delete('/settings/sessions/'.str_repeat('0', 64))->assertNotFound();

    // The other tenant's user, on the own host, cannot end a session of this tenant either.
    $this->actingAs($foreignUser)->withSession(['auth.password_confirmed_at' => time()])
        ->delete('http://other.test/settings/sessions/'.app(Sessions::class)->key($mine))->assertNotFound();

    expect(DB::table('sessions')->whereIn('id', [$stranger, $foreign, $mine])->count())->toBe(3)
        ->and(AuditEntry::query()->where('action', 'auth.session_ended')->exists())->toBeFalse();
});

it('keeps only "sign out other sessions" when sessions are not kept in the database', function () {
    config(['session.driver' => 'array']);

    $this->actingAs($this->user)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->get(route('security.edit'))
        ->assertInertia(fn (AssertableInertia $page) => $page->where('sessions', null)->where('otherSessions', null));
});

it('asks for a recent confirmation and limits the rate', function () {
    $route = Route::getRoutes()->getByName('sessions.destroy-one');

    expect($route?->gatherMiddleware())->toContain(RequirePassword::class, 'access:self')
        ->and(collect($route?->gatherMiddleware())->contains(fn (mixed $m): bool => is_string($m) && str_starts_with($m, 'throttle:')))->toBeTrue();

    $mine = otherSession($this->user, CHROME_WINDOWS, '203.0.113.47');
    $this->actingAs($this->user)->delete('/settings/sessions/'.app(Sessions::class)->key($mine))->assertRedirect(route('password.confirm'));
});
