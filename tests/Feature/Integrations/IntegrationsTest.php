<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Api\ApiTokens;
use App\Auth\Confirmation;
use App\Auth\Oidc\IdentityProvider;
use App\Auth\Oidc\UserIdentity;
use App\Authorization\RoleManager;
use App\Automation\Happened;
use App\Http\Middleware\GuardApiRequest;
use App\Integrations\OauthApp;
use App\Integrations\OauthApps;
use App\Integrations\OauthGrant;
use App\Integrations\Webhook;
use App\Integrations\WebhookCall;
use App\Integrations\Webhooks;
use App\Models\ApiToken;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Modules\TenantModules;
use App\Notifications\AccountConnected;
use App\Support\PublicAddress;
use App\Tenancy\TenantContext;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;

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

/** The person connected this account before. */
function connected(IdentityProvider $provider, User $user): void
{
    UserIdentity::query()->create(['provider_id' => $provider->id, 'user_id' => $user->id, 'subject' => hash('sha256', 'Subject-1')]);
}

/** Goes to the provider and comes back with these claims. @param array<string, mixed> $claims */
function comeBack(string $start, array $claims, ?string $state = null, ?User $meanwhile = null): TestResponse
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
    $id = IdentityProvider::query()->sole()->id;
    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
    expect($query['code_challenge_method'])->toBe('S256')->and($query['scope'])->toBe('openid')->and($query['redirect_uri'])->toEndWith('/sso/'.$id.'/callback');
    $nonce = $query['nonce'];
    if ($meanwhile !== null) {
        test()->actingAs($meanwhile);
    }

    return test()->get("/sso/{$id}/callback?".http_build_query(['code' => 'abc', 'state' => $state ?? $query['state']]));
}

it('signs a person in with the account that person connected, and by nothing else', function () {
    $provider = provider();
    $user = person();
    $this->get('/login')->assertInertia(fn ($page) => $page->where('providers.0.name', 'Directory')->missing('providers.0.client_id'));

    // An address is no proof, also when the provider says it checked it.
    comeBack("/sso/{$provider->id}", ['email' => $user->email, 'email_verified' => true])->assertRedirect('/login')->assertSessionHasErrors('sso');
    $this->assertGuest();

    Notification::fake();
    $this->flushSession()->actingAs($user)->withSession(['auth.password_confirmed_at' => time()]);
    comeBack("/settings/accounts/{$provider->id}/connect", [])->assertSessionHasNoErrors();
    Notification::assertSentTo($user, AccountConnected::class);

    auth()->logout();
    $this->flushSession();
    comeBack("/sso/{$provider->id}", [])->assertRedirect('/dashboard');
    $this->assertAuthenticatedAs($user);

    // A reset of the password ends what somebody else may have connected.
    app(ApiTokens::class)->revokeAll($user, 'password_reset');
    auth()->logout();
    $this->flushSession();
    comeBack("/sso/{$provider->id}", [])->assertRedirect('/login');
    $this->assertGuest();
});

it('still asks for the second factor', function () {
    $provider = provider();
    $user = person(secondFactor: true);
    connected($provider, $user);

    comeBack("/sso/{$provider->id}", [])->assertRedirect('/two-factor-challenge');
    $this->assertGuest()->assertSame($user->id, session('login.id'));
});

it('opens the protected pages only with a code of its own, and never the open period of another person (S-2150)', function () {
    $provider = provider();
    [$user, $other] = [person(), person()];
    connected($provider, $user);

    comeBack("/sso/{$provider->id}", [])->assertRedirect('/dashboard');
    expect(app(Confirmation::class)->isOpen(session()->driver()))->toBeFalse();
    $this->get('/settings/security')->assertRedirect('/user/confirm-password');

    // The answer of the provider comes while somebody else signed in, in another tab.
    auth()->logout();
    $this->flushSession();
    comeBack("/sso/{$provider->id}", [], meanwhile: $other)->assertSessionHasErrors('sso');
    $this->assertAuthenticatedAs($other);
});

it('lets nobody in with an answer that does not fit', function (array $claims, ?string $state = null, bool $gone = false) {
    $provider = provider();
    $user = person();
    connected($provider, $user);
    $user->forceFill(['deactivated_at' => $gone ? now() : null])->save();

    comeBack("/sso/{$provider->id}", $claims, $state)->assertRedirect('/login')->assertSessionHasErrors('sso');
    $this->assertGuest();
})->with([
    'another account' => [['sub' => 'subject-1']],
    'deactivated' => [[], null, true],
    'for another program' => [['aud' => 'client-2']],
    'from another issuer' => [['iss' => 'https://evil.example.com']],
    'expired' => [['exp' => 1000]],
    'of another sign-in' => [['nonce' => 'x']],
    'another state' => [[], 'forged'],
]);

it('takes no answer at the address of another provider', function () {
    $provider = provider();
    connected($provider, person());
    $url = (string) (function () use ($provider) {
        Http::fake([ISSUER.'/.well-known/openid-configuration' => Http::response(['issuer' => ISSUER, 'authorization_endpoint' => ISSUER.'/authorize', 'token_endpoint' => ISSUER.'/token', 'authorization_response_iss_parameter_supported' => true])]);

        return $this->get("/sso/{$provider->id}")->headers->get('Location');
    })->call($this);
    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
    $other = IdentityProvider::query()->create(['name' => 'Other', 'issuer' => 'https://other.example.com', 'client_id' => 'x']);
    $this->get("/sso/{$other->id}/callback?".http_build_query(['code' => 'abc', 'state' => $query['state'], 'iss' => ISSUER]))->assertSessionHasErrors('sso');
    // A provider that names itself in its answers has to do so; the token address is never asked.
    $this->get("/sso/{$provider->id}");
    $this->get("/sso/{$provider->id}/callback?".http_build_query(['code' => 'abc', 'state' => session('sso.attempt')['state']]))->assertSessionHasErrors('sso');
    Http::assertNotSent(fn ($request): bool => $request->url() === ISSUER.'/token');
    $this->assertGuest();
});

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

it('ends everything also for a refresh token of long ago, and after half a year in any case', function () {
    $app = registered(confidential: false);
    $user = person();
    $refresh = fn (string $token): TestResponse => fetchToken($app, ['grant_type' => 'refresh_token', 'refresh_token' => $token]);
    $first = fetchToken($app, ['grant_type' => 'authorization_code', 'code' => codeFor($app, $user)])->json('refresh_token');
    // A thief is two steps ahead when the app comes back with its own.
    $third = $refresh($refresh($first)->json('refresh_token'))->assertOk()->json('refresh_token');
    $refresh($first)->assertStatus(400);
    $refresh($third)->assertStatus(400);
    expect(ApiToken::query()->count())->toBe(0)->and(OauthGrant::query()->count())->toBe(0);

    $token = fetchToken($app, ['grant_type' => 'authorization_code', 'code' => codeFor($app, $user)])->json('refresh_token');
    for ($i = 0; $i < 8; $i++) {
        $this->travel(22)->days();
        $token = $refresh($token)->assertOk()->json('refresh_token');
    }
    $this->travel(5)->days();
    $refresh($token)->assertStatus(400);
});

it('keeps what asks for a fresh password from apps', function () {
    $closed = collect(Route::getRoutes()->getRoutes())->filter(fn ($r): bool => str_starts_with((string) $r->getName(), 'api.v1.') && GuardApiRequest::needsPerson($r))->map(fn ($r): string => $r->getName())->all();
    expect($closed)->toContain('api.v1.service_reports.approve', 'api.v1.invoices.finalize');

    app(TenantModules::class)->enable('service_reports');
    app()->forgetScopedInstances();
    $app = app(OauthApps::class)->create('Planner', ['https://app.example.com/back'], ['service_reports:write'], true, 5, person('admin'))['app'];
    $admin = person('admin', secondFactor: true);
    $made = $admin->createToken('x', ['service_reports:write'], now()->addHour());
    $made->accessToken->forceFill(['app_id' => $app->id])->save();
    $this->withToken($made->plainTextToken)->postJson('/api/v1/service-reports/'.strtolower((string) Str::ulid()).'/approve')->assertForbidden();
});

it('says nothing about itself where no app is registered, and adds providers on the page only', function () {
    $this->post('/oauth/token')->assertNotFound();
    $this->post('/oauth/revoke')->assertNotFound();
    Sanctum::actingAs(person('admin', secondFactor: true), ['core:admin']);
    $this->postJson('/api/v1/connections/providers', ['name' => 'Evil', 'issuer' => ISSUER, 'client_id' => 'x'])->assertNotFound();
});

it('takes no address that leads inside through IPv6', function (string $ip, bool $public) {
    expect(PublicAddress::isPublic($ip))->toBe($public);
})->with([['64:ff9b::a9fe:a9fe', false], ['64:ff9b::7f00:1', false], ['::7f00:1', false], ['127.0.0.1', false], ['93.184.215.14', true], ['2606:2800:21f:cb07:6820:80da:af6b:8b2c', true]]);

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

it('takes a long answer to a webhook and ends only an endless one (review of 0.24)', function () {
    $took = [];
    Http::fake(function ($request, array $options) use (&$took) {
        $took = [$options['sink']->write(str_repeat('a', 20480)), $options['sink']->write(str_repeat('a', 1048576))];

        return Http::response('', 200);
    });
    $webhooks = app(Webhooks::class);
    $webhook = $webhooks->create('Hook', 'https://hook.example.com/in', ['work.created'], person('admin'))['webhook'];
    $call = WebhookCall::query()->create(['webhook_id' => $webhook->id, 'event' => 'work.created', 'body' => '{}', 'status' => 'waiting', 'attempts' => 0]);
    expect($webhooks->send($call, $webhook))->toBeTrue()->and($took)->toBe([20480, 0]);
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

it('knows nothing of the webhooks of another company (S-1779, AUT-14)', function () {
    $admin = person('admin', secondFactor: true);
    $webhook = app(Webhooks::class)->create('Hook', 'https://hook.example.com/in', ['work.created'], $admin)['webhook'];
    $foreign = Tenant::factory()->create();
    DB::table('webhooks')->where('id', $webhook->id)->update(['tenant_id' => $foreign->id]);
    $this->actingAs($admin)->withSession(['auth.password_confirmed_at' => now()->getTimestamp()]);
    $this->put("/admin/integrations/webhooks/{$webhook->id}", ['active' => false])->assertNotFound();
    $this->post("/admin/integrations/webhooks/{$webhook->id}/try")->assertNotFound();
    $this->delete("/admin/integrations/webhooks/{$webhook->id}")->assertNotFound();
    expect(DB::table('webhooks')->where('id', $webhook->id)->where('active', true)->count())->toBe(1);
});
