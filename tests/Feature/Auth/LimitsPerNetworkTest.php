<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Http\Middleware\UniformResponseTime;
use App\Models\User;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;

/*
 * Every limit per address counts IPv6 by /64, the network one subscriber has: 2^64 addresses that are one visitor
 * (S-1950). Documentation addresses (RFC 3849, RFC 5737).
 */

/** @return list<string> the keys a visitor is counted under */
function limKeys(string $limiter, string $ip): array
{
    $request = Request::create('/login', 'POST', server: ['REMOTE_ADDR' => $ip]);
    $request->setRouteResolver(fn () => Route::getRoutes()->getByName('login.store'));
    $limits = (RateLimiter::limiter($limiter) ?? throw new LogicException("No limiter {$limiter}."))($request);

    return array_map(fn (Limit $limit): string => (string) $limit->key, Arr::wrap($limits));
}

it('counts the addresses of one IPv6 network as one visitor, and those of another apart', function (string $limiter) {
    $one = limKeys($limiter, '2001:db8:0:66::1');
    expect(limKeys($limiter, '2001:db8:0:66:ffff:ffff:ffff:9'))->toBe($one)
        ->and(array_intersect(limKeys($limiter, '2001:db8:0:67::1'), $one))->toBe([])
        ->and(array_intersect(limKeys($limiter, '203.0.113.8'), limKeys($limiter, '203.0.113.7')))->toBe([])
        // IPv4 as some servers write it is no network of IPv6.
        ->and(array_intersect(limKeys($limiter, '::ffff:203.0.113.8'), limKeys($limiter, '::ffff:203.0.113.7')))->toBe([]);
})->with(['login', 'passkey-question', 'api', 'api-ip', 'audit-export', 'audit-verify']);

it('stops wrong passwords that each come from another address of one network, and nobody else (S-1950)', function () {
    $user = User::factory()->create();
    $try = fn (string $ip, string $email, string $password) => $this->withServerVariables(['REMOTE_ADDR' => $ip])->post(route('login.store'), ['email' => $email, 'password' => $password]);
    for ($i = 1; $i <= 20; $i++) {
        $try("2001:db8:0:66::{$i}", "nobody{$i}@example.test", 'wrong')->assertRedirect();
    }
    $try('2001:db8:0:66::9999', 'nobody@example.test', 'wrong')->assertTooManyRequests();
    $try('2001:db8:0:25::1', $user->email, 'password')->assertRedirect();
    $this->assertAuthenticatedAs($user);
});

it('counts the same way on pages with a limit of their own', function () {
    Route::get('lim-probe', fn () => 'ok')->middleware(['access:public', 'throttle:2,1']);
    $ask = fn (string $ip) => $this->withServerVariables(['REMOTE_ADDR' => $ip])->get('/lim-probe');
    $ask('2001:db8:0:66::1')->assertOk();
    $ask('2001:db8:0:66::2')->assertOk();
    $ask('2001:db8:0:66::3')->assertTooManyRequests();
    $ask('2001:db8:0:67::1')->assertOk();
});

it('counts the same way on the page of a reset link', function () {
    $ask = fn (string $ip) => $this->withServerVariables(['REMOTE_ADDR' => $ip])->get(route('password.reset', ['token' => 'x']));
    RateLimiter::increment('password-reset:2001:db8:0:66::', 60, UniformResponseTime::RESET_TRIES);
    $ask('2001:db8:0:66::1')->assertTooManyRequests();
    expect($ask('2001:db8:0:67::1')->status())->not->toBe(429);
});
