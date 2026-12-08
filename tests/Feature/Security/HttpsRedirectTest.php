<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Http\Middleware\RedirectToHttps;
use App\Http\Middleware\ResolveTenant;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Middleware\TrustProxies;

/*
 * BL-039 (SEC-10): on plain hosting no web server rule sends plain HTTP to
 * HTTPS, so the application does it whenever APP_URL is https.
 */

it('sends a plain HTTP request to HTTPS when APP_URL is https', function () {
    config(['app.url' => 'https://localhost']);

    $this->get('http://localhost/login?next=1')
        ->assertStatus(301)
        ->assertHeader('Location', 'https://localhost/login?next=1')
        ->assertHeader('X-Robots-Tag');
});

it('keeps the method of a form sent over plain HTTP', function () {
    config(['app.url' => 'https://localhost']);

    $this->post('http://localhost/login')->assertStatus(308)->assertHeader('Location', 'https://localhost/login');
});

it('leaves HTTPS requests and an http APP_URL alone', function () {
    config(['app.url' => 'https://localhost']);
    $this->get('https://localhost/login')->assertOk();

    config(['app.url' => 'http://localhost']);
    $this->get('http://localhost/login')->assertOk();
});

it('believes HTTPS from the configured proxy only', function () {
    config(['app.url' => 'https://localhost', 'trustedproxy.proxies' => '172.31.240.10']);

    $this->withServerVariables(['REMOTE_ADDR' => '172.31.240.10'])->withHeaders(['X-Forwarded-Proto' => 'https'])
        ->get('http://localhost/login')->assertOk()->assertHeader('Strict-Transport-Security');
});

it('does not loop behind a proxy that is not configured, and grants it nothing', function () {
    config(['app.url' => 'https://localhost']);

    // The header can only spare its sender a redirect; HTTPS is still not believed.
    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])->withHeaders(['X-Forwarded-Proto' => 'https'])
        ->get('http://localhost/login')->assertOk()->assertHeaderMissing('Strict-Transport-Security');
});

it('answers the health check inside the server over plain HTTP', function () {
    config(['app.url' => 'https://localhost', 'health.allowed_ips' => '127.0.0.1']);

    $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1'])->get('http://localhost/health')->assertOk();
});

it('decides after the configured proxy is believed', function () {
    $global = app(Kernel::class)->getGlobalMiddleware();
    $position = fn (string $class): int|false => array_search($class, $global, true);

    expect($position(RedirectToHttps::class))->toBeGreaterThan($position(TrustProxies::class))
        ->and($position(RedirectToHttps::class))->toBeGreaterThan($position(ResolveTenant::class));
});

it('takes the port from APP_URL, never from the Host header', function () {
    config(['app.url' => 'https://localhost']);

    $this->get('http://localhost:8080/login')->assertStatus(301)->assertHeader('Location', 'https://localhost/login');

    config(['app.url' => 'https://localhost:8443']);
    $this->get('http://localhost/login')->assertStatus(301)->assertHeader('Location', 'https://localhost:8443/login');
});

it('redirects to the host of the tenant only, never to an unknown host', function () {
    config(['app.url' => 'https://localhost']);

    $this->get('http://unknown.example.test/login')->assertNotFound()->assertHeaderMissing('Location');
});
