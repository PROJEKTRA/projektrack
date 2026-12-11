<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Api\ApiTokens;
use App\Auth\Oidc\IdentityProvider;
use App\Auth\Oidc\UserIdentity;
use App\Authorization\RoleManager;
use App\Automation\Happened;
use App\Integrations\OauthApp;
use App\Integrations\OauthApps;
use App\Integrations\OauthGrant;
use App\Integrations\Webhook;
use App\Integrations\WebhookCall;
use App\Integrations\Webhooks;
use App\Models\ApiToken;
use App\Models\Role;
use App\Models\User;
use App\Support\PublicAddress;
use App\Tenancy\TenantContext;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;

/*
 * PRD-INT-02: apps with OAuth 2.0 and signed webhooks.
 * PRD-INT-06: sign-in with an account of an OpenID Connect provider.
 */

const ISSUER = 'https://login.example.com/tenant';

beforeEach(function () {
    $this->app->instance(PublicAddress::class, new class extends PublicAddress
    {
        protected function addresses(string $host): array
        {
            return in_array($host, ['login.example.com', 'hook.example.com'], true) ? ['93.184.215.14'] : [];
        }
    });
    Http::preventStrayRequests();
});

function person(string $role = 'employee', bool $secondFactor = false): User
{
    $user = ($secondFactor ? User::factory()->withTwoFactor() : User::factory())->create(['locale' => 'en']);
    app(RoleManager::class)->assign($user, Role::query()->where('key', $role)->firstOrFail());

    return $user;
}

function provider(): IdentityProvider
{
    return IdentityProvider::query()->create(['name' => 'Directory', 'issuer' => ISSUER, 'client_id' => 'client-1', 'client_secret' => 'top secret']);
}

/** Goes to the provider and comes back with these claims. @param array<string, mixed> $claims */
function comeBack(string $start, array $claims, ?string $state = null): TestResponse
{
    $nonce = '';
    Http::swap(new Factory);
    Http::fake([
        ISSUER.'/.well-known/openid-configuration' => Http::response(['issuer' => ISSUER, 'authorization_endpoint' => ISSUER.'/authorize', 'token_endpoint' => ISSUER.'/token']),
        ISSUER.'/token' => function () use (&$nonce, $claims) {
            $payload = [...['iss' => ISSUER, 'aud' => 'client-1', 'sub' => 'Subject-1', 'exp' => time() + 300, 'iat' => time(), 'nonce' => $nonce], ...$claims];

            return Http::response(['id_token' => 'e30.'.rtrim(strtr(base64_encode((string) json_encode($payload)), '+/', '-_'), '=').'.c2ln']);
        },
    ]);
    $url = (string) test()->get($start)->assertRedirect()->headers->get('Location');
    expect($url)->toStartWith(ISSUER.'/authorize?');
    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
    expect($query['code_challenge_method'])->toBe('S256')->and($query['scope'])->toBe('openid email');
    $nonce = $query['nonce'];

    return test()->get('/sso/callback?'.http_build_query(['code' => 'abc', 'state' => $state ?? $query['state']]));
}

it('signs a person in by the checked address the first time and by the account after that', function () {
    $provider = provider();
    $user = person();
    $this->get('/login')->assertInertia(fn ($page) => $page->where('providers.0.name', 'Directory')->missing('providers.0.client_id'));

    comeBack("/sso/{$provider->id}", ['email' => strtoupper($user->email), 'email_verified' => true])->assertRedirect('/dashboard');
    $this->assertAuthenticatedAs($user);

    auth()->logout();
    $this->flushSession();
    // The address changed there; the account is the same.
    comeBack("/sso/{$provider->id}", ['email' => 'new@example.com', 'email_verified' => true])->assertRedirect('/dashboard');
    $this->assertAuthenticatedAs($user);
    expect(DB::table('audit_log')->where('action', 'sso.connected')->count())->toBe(1);
});

it('still asks for the second factor', function () {
    $provider = provider();
    $user = person(secondFactor: true);

    comeBack("/sso/{$provider->id}", ['email' => $user->email, 'email_verified' => true])->assertRedirect('/two-factor-challenge');
    $this->assertGuest()->assertSame($user->id, session('login.id'));
});

it('lets nobody in who is not known here', function (array $claims, ?string $state = null) {
    $provider = provider();
    $user = person();
    $other = person();
    $other->forceFill(['deactivated_at' => now()])->save();
    $claims = array_map(fn ($v) => $v === 'USER' ? $user->email : ($v === 'GONE' ? $other->email : $v), $claims);

    comeBack("/sso/{$provider->id}", $claims, $state)->assertRedirect('/login')->assertSessionHasErrors('sso');
    $this->assertGuest();
    expect(UserIdentity::query()->count())->toBe(0);
})->with([
    'address not checked' => [['email' => 'USER']],
    'address checked in words only' => [['email' => 'USER', 'email_verified' => 'true']],
    'unknown address' => [['email' => 'nobody@example.com', 'email_verified' => true]],
    'deactivated' => [['email' => 'GONE', 'email_verified' => true]],
    'for another program' => [['email' => 'USER', 'email_verified' => true, 'aud' => 'client-2']],
    'from another issuer' => [['email' => 'USER', 'email_verified' => true, 'iss' => 'https://evil.example.com']],
    'expired' => [['email' => 'USER', 'email_verified' => true, 'exp' => 1000]],
    'of another sign-in' => [['email' => 'USER', 'email_verified' => true, 'nonce' => 'x']],
    'another state' => [['email' => 'USER', 'email_verified' => true], 'forged'],
]);

it('connects an account to the person who is signed in, once', function () {
    $provider = provider();
    [$first, $second] = [person(), person()];

    $this->actingAs($first)->withSession(['auth.password_confirmed_at' => time()]);
    comeBack("/settings/accounts/{$provider->id}/connect", [])->assertRedirect('/settings/apps')->assertSessionHasNoErrors();
    expect(UserIdentity::query()->sole()->user_id)->toBe($first->id);

    auth()->logout();
    $this->flushSession()->actingAs($second)->withSession(['auth.password_confirmed_at' => time()]);
    comeBack("/settings/accounts/{$provider->id}/connect", [])->assertSessionHasErrors('sso');
    // Nor may the second person take it away from the first.
    $this->delete('/settings/accounts/'.UserIdentity::query()->sole()->id)->assertNotFound();
    expect(UserIdentity::query()->sole()->user_id)->toBe($first->id);
});

/** @return array{app: OauthApp, secret: string|null, verifier: string, query: array<string, string>} */
function registered(bool $confidential = true): array
{
    $made = app(OauthApps::class)->create('Planner', ['https://app.example.com/back'], ['core:read', 'core:write'], $confidential, 5, person('admin'));
    $verifier = str_repeat('v', 43);

    return [...$made, 'verifier' => $verifier, 'query' => ['response_type' => 'code', 'client_id' => $made['app']->id, 'redirect_uri' => 'https://app.example.com/back', 'scope' => 'core:read', 'state' => 'xyz', 'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='), 'code_challenge_method' => 'S256']];
}

/** @param array{app: OauthApp, secret: string|null, verifier: string, query: array<string, string>} $app */
function codeFor(array $app, User $user): string
{
    $url = (string) test()->actingAs($user)->withHeaders(['X-Inertia' => 'true'])->post('/oauth/authorize', [...$app['query'], 'allow' => true])->assertStatus(409)->headers->get('X-Inertia-Location');
    expect($url)->toStartWith('https://app.example.com/back?');
    parse_str((string) parse_url($url, PHP_URL_QUERY), $answer);
    expect($answer['state'])->toBe('xyz');
    auth()->logout();
    test()->flushSession()->flushHeaders();

    return (string) $answer['code'];
}

/** @param array<string, mixed> $app @param array<string, string> $more */
function fetchToken(array $app, array $more): TestResponse
{
    return test()->post('/oauth/token', ['client_id' => $app['app']->id, 'client_secret' => $app['secret'] ?? '', 'redirect_uri' => 'https://app.example.com/back', 'code_verifier' => $app['verifier'], ...$more]);
}

it('gives an app a token for what a person allowed, and no more', function () {
    $app = registered();
    $user = person();
    $this->actingAs($user)->get('/oauth/authorize?'.http_build_query($app['query']))->assertOk()
        ->assertInertia(fn ($page) => $page->component('auth/Authorize')->where('app', 'Planner')->has('scopes', 1));

    $tokens = fetchToken($app, ['grant_type' => 'authorization_code', 'code' => codeFor($app, $user)])->assertOk()->json();
    expect($tokens['scope'])->toBe('core:read')->and($tokens['expires_in'])->toBe(3600);

    // An employee may not make tokens, but may use an app the administrator chose.
    $this->withToken($tokens['access_token'])->getJson('/api/v1/me')->assertOk();
    $this->app['auth']->forgetGuards();
    $this->withToken($tokens['access_token'])->postJson('/api/v1/notifications/read')->assertForbidden();
    expect(app(ApiTokens::class)->of($user))->toBe([])
        ->and(ApiToken::query()->sole()->appLimit())->toBe(5);

    // Taken back: the token ends at once.
    $this->app['auth']->forgetGuards();
    $this->flushHeaders()->actingAs($user)->get('/settings/apps')->assertInertia(fn ($page) => $page->where('apps.0.name', 'Planner'));
    $this->delete("/settings/apps/{$app['app']->id}")->assertRedirect();
    expect(ApiToken::query()->count())->toBe(0)->and(OauthGrant::query()->count())->toBe(0);
});

it('replaces a refresh token at every use and ends everything when an old one comes back', function () {
    $app = registered(confidential: false);
    $user = person();
    $first = fetchToken($app, ['grant_type' => 'authorization_code', 'code' => codeFor($app, $user)])->json();
    $second = fetchToken($app, ['grant_type' => 'refresh_token', 'refresh_token' => $first['refresh_token']])->assertOk()->json();
    expect(ApiToken::query()->count())->toBe(1);

    fetchToken($app, ['grant_type' => 'refresh_token', 'refresh_token' => $first['refresh_token']])->assertStatus(400)->assertExactJson(['error' => 'invalid_grant']);
    fetchToken($app, ['grant_type' => 'refresh_token', 'refresh_token' => $second['refresh_token']])->assertStatus(400);
    expect(ApiToken::query()->count())->toBe(0);
});

it('refuses codes that do not fit', function () {
    $app = registered();
    $user = person();
    $code = codeFor($app, $user);
    fetchToken($app, ['grant_type' => 'authorization_code', 'code' => $code, 'client_secret' => 'wrong'])->assertStatus(401)->assertExactJson(['error' => 'invalid_client']);
    fetchToken($app, ['grant_type' => 'authorization_code', 'code' => $code, 'code_verifier' => str_repeat('w', 43)])->assertStatus(400);
    fetchToken($app, ['grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => 'https://app.example.com/other'])->assertStatus(400);
    fetchToken($app, ['grant_type' => 'authorization_code', 'code' => $code])->assertOk();
    // A second use ends what the first got.
    fetchToken($app, ['grant_type' => 'authorization_code', 'code' => $code])->assertStatus(400);
    expect(ApiToken::query()->count())->toBe(0);

    $late = codeFor($app, $user);
    $this->travel(2)->minutes();
    fetchToken($app, ['grant_type' => 'authorization_code', 'code' => $late])->assertStatus(400);
});

it('sends nobody to an address that is not registered, and asks for nothing the app may not have', function () {
    $app = registered();
    $user = person();
    $this->actingAs($user)->get('/oauth/authorize?'.http_build_query([...$app['query'], 'redirect_uri' => 'https://evil.example.com/back']))->assertNotFound();
    foreach ([['scope' => 'core:admin'], ['code_challenge_method' => 'plain'], ['code_challenge' => ''], ['response_type' => 'token']] as $bad) {
        $url = (string) $this->get('/oauth/authorize?'.http_build_query([...$app['query'], ...$bad]))->assertRedirect()->headers->get('Location');
        expect($url)->toStartWith('https://app.example.com/back?error=');
    }
    expect(array_keys(app(OauthApps::class)->scopes()))->not->toContain('core:admin');
});

it('calls a webhook signed, and only for what it listens to', function () {
    config(['queue.default' => 'sync']);
    Http::fake(['hook.example.com/*' => Http::response('', 204)]);
    $made = app(Webhooks::class)->create('Hook', 'https://hook.example.com/in', ['work.created'], person('admin'));
    $tenant = app(TenantContext::class)->current();

    event(new Happened('work.created', null, 'p1', 'u1', ['to' => 'done'], ['secret' => 'never sent']));
    // The job takes the company along and leaves none behind.
    app(TenantContext::class)->set($tenant);
    event(new Happened('work.moved', null, 'p1'));

    $sent = Http::recorded();
    expect($sent)->toHaveCount(1);
    $request = $sent[0][0];
    preg_match('/^t=(\d+),v1=([a-f0-9]{64})$/', $request->header('X-Signature')[0], $signature);
    expect(hash_hmac('sha256', "{$signature[1]}.{$request->body()}", $made['secret']))->toBe($signature[2])
        ->and($request->body())->toContain('"event":"work.created"')->not->toContain('never sent')
        ->and(WebhookCall::query()->sole()->status)->toBe('sent');
});

it('switches a webhook off that nobody answers', function () {
    Http::fake(['hook.example.com/*' => Http::response('', 500)]);
    $webhooks = app(Webhooks::class);
    $webhook = $webhooks->create('Hook', 'https://hook.example.com/in', ['work.created'], person('admin'))['webhook'];
    for ($i = 0; $i < 10; $i++) {
        $call = WebhookCall::query()->create(['webhook_id' => $webhook->id, 'event' => 'work.created', 'body' => '{}', 'status' => 'waiting', 'attempts' => 4]);
        expect($webhooks->send($call, $webhook))->toBeFalse();
        $webhooks->givenUp($call, $webhook->refresh());
    }
    expect($webhook->refresh()->active)->toBeFalse()->and(DB::table('audit_log')->where('action', 'webhooks.switched_off')->count())->toBe(1);
});

it('lets administrators set up connections behind a fresh password, and nobody else', function () {
    $this->actingAs(person())->withSession(['auth.password_confirmed_at' => time()])->get('/admin/integrations')->assertForbidden();
    auth()->logout();
    $this->flushSession()->actingAs(person('admin', secondFactor: true))->get('/admin/integrations')->assertRedirect('/user/confirm-password');
    $this->withSession(['auth.password_confirmed_at' => time()]);
    Http::fake([ISSUER.'/.well-known/openid-configuration' => Http::response(['issuer' => ISSUER, 'authorization_endpoint' => ISSUER.'/a', 'token_endpoint' => ISSUER.'/t']), '*' => Http::response('', 404)]);

    $this->post('/admin/integrations/providers', ['name' => 'Directory', 'issuer' => 'https://login.example.com/other', 'client_id' => 'x'])->assertSessionHasErrors('issuer');
    $this->post('/admin/integrations/providers', ['name' => 'Directory', 'issuer' => ISSUER, 'client_id' => 'x', 'client_secret' => 'hidden'])->assertSessionHasNoErrors();
    expect(DB::table('identity_providers')->value('client_secret'))->not->toContain('hidden');
    $this->post('/admin/integrations/apps', ['name' => 'App', 'redirects' => ['http://app.example.com'], 'scopes' => ['core:read'], 'confidential' => true, 'per_minute' => 60])->assertSessionHasErrors('redirects');
    $this->post('/admin/integrations/webhooks', ['name' => 'Hook', 'url' => 'http://10.0.0.1/', 'events' => ['work.created']])->assertSessionHasErrors();
    expect(Webhook::query()->count())->toBe(0);
    $this->get('/admin/integrations')->assertOk()->assertInertia(fn ($page) => $page->component('admin/Integrations')->missing('providers.0.client_secret'));
});
