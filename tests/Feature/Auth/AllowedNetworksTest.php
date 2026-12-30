<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Api\ApiTokens;
use App\Auth\AllowedNetworks;
use App\Auth\LoginThrottle;
use App\Authorization\RoleManager;
use App\Doctor\Doctor;
use App\Doctor\Finding;
use App\Models\AuditEntry;
use App\Models\Role;
use App\Models\Setting;
use App\Models\User;
use App\Settings\Settings;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\ViewErrorBag;

/*
 * S-1883: people of the company get in only from its networks. Documentation addresses (RFC 5737, RFC 3849).
 */
beforeEach(function () {
    $this->emir = User::factory()->withTwoFactor()->create(['locale' => 'en']);
    app(RoleManager::class)->assign($this->emir, Role::query()->where('key', 'admin')->firstOrFail());
    app()->forgetScopedInstances();
});

/** The same browser at another address. */
function anAt(string $ip): mixed
{
    return test()->withServerVariables(['REMOTE_ADDR' => $ip]);
}

/** @param list<string> $networks */
function anOnly(array $networks = ['203.0.113.0/24', '2001:db8:10::/48']): void
{
    Setting::query()->updateOrCreate(['scope_type' => 'tenant', 'scope_id' => '', 'key' => AllowedNetworks::KEY], ['value' => array_map(fn (string $n): array => ['network' => $n, 'name' => 'Office'], $networks), 'lock_version' => 1]);
    app(Settings::class)->forget();
}

function anSignIn(string $email, string $password = 'password'): mixed
{
    return test()->post(route('login.store'), ['email' => $email, 'password' => $password]);
}

/** What the sign-in form says after a refused try. */
function anError(): ?string
{
    $errors = session('errors');

    return $errors instanceof ViewErrorBag ? $errors->first('email') : ($errors['default']['messages']['email'][0] ?? null);
}

it('switches the list on and writes it down', function () {
    $this->actingAs($this->emir)->withSession(['auth.password_confirmed_at' => time()]);
    $save = fn (array $rows) => anAt('203.0.113.7')->put('/admin/sign-in-networks', ['networks' => $rows]);
    $save([['network' => '203.0.113.7/24', 'name' => 'Office'], ['network' => '2001:db8:10::/48', 'name' => 'Office 6']])->assertSessionHasNoErrors()->assertRedirect();
    anAt('203.0.113.7')->get('/admin/sign-in-networks')->assertOk()->assertInertia(fn ($page) => $page->component('admin/SignInNetworks')->where('own', '203.0.113.7')->where('hidden', false)->where('off', false)->where('networks.0', ['network' => '203.0.113.0/24', 'name' => 'Office'])->has('networks', 2));
    expect(AuditEntry::query()->where('action', 'core.sign_in_networks_changed')->sole()->contextData())->toEqual(['from' => [], 'to' => [['network' => '203.0.113.0/24', 'name' => 'Office'], ['network' => '2001:db8:10::/48', 'name' => 'Office 6']]]);
    // The same again is no change; an empty list lets everybody in.
    $save([['network' => '203.0.113.0/24', 'name' => 'Office'], ['network' => '2001:db8:10::/48', 'name' => 'Office 6']])->assertSessionHasNoErrors();
    expect(AuditEntry::query()->where('action', 'core.sign_in_networks_changed')->count())->toBe(1);
    $save([])->assertSessionHasNoErrors();
    anAt('198.51.100.20')->get('/dashboard')->assertOk();
});

it('suggests the network instead of an own IPv6 address, which changes by itself (S-1950)', function () {
    $this->actingAs($this->emir)->withSession(['auth.password_confirmed_at' => time()]);
    $asked = fn (string $ip) => anAt($ip)->get('/admin/sign-in-networks')->assertOk()->inertiaProps('suggested');
    expect($asked('2001:db8:10:5:a1b2:c3d4:e5f6:1'))->toBe('2001:db8:10:5::/64')->and($asked('203.0.113.7'))->toBe('203.0.113.7')->and($asked('::ffff:203.0.113.7'))->toBe('203.0.113.7');
    anAt('2001:db8:10:5::1')->put('/admin/sign-in-networks', ['networks' => [['network' => '2001:db8:10:5::/64', 'name' => 'Office']]])->assertSessionHasNoErrors();
    // The day after, with another address.
    anAt('2001:db8:10:5:ffff::9')->get('/dashboard')->assertOk();
});

it('refuses a list without the own address, and what is no network', function () {
    $this->actingAs($this->emir)->withSession(['auth.password_confirmed_at' => time()]);
    $save = fn (string $network, string $name = 'Office') => anAt('203.0.113.7')->put('/admin/sign-in-networks', ['networks' => [['network' => $network, 'name' => $name]]]);
    $save('198.51.100.0/24')->assertSessionHasErrors(['networks' => __('core:sign_in_networks.own_missing', ['address' => '203.0.113.7'])]);
    foreach (['0.0.0.0/0', '203.0.113.0/33', '203.0.113', 'office.example', '203.0.113.0/-1', '203.0.113.0/24/8', '::/0'] as $wrong) {
        $save($wrong)->assertSessionHasErrors('networks.0.network');
    }
    $save('203.0.113.7', '')->assertSessionHasErrors('networks.0.name');
    expect(app(AllowedNetworks::class)->list())->toBe([]);
});

it('cannot be switched on while a proxy hides the addresses', function () {
    $this->actingAs($this->emir)->withSession(['auth.password_confirmed_at' => time()]);
    $save = fn () => $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.2', 'HTTP_X_FORWARDED_FOR' => '203.0.113.7'])->put('/admin/sign-in-networks', ['networks' => [['network' => '10.0.0.2', 'name' => 'x'], ['network' => '203.0.113.7', 'name' => 'y']]]);
    $save()->assertSessionHasErrors(['networks' => __('core:sign_in_networks.proxy')]);
    expect(__('core:sign_in_networks.proxy'))->toContain('TRUSTED_PROXIES');
    // Named, it works; when every address is believed, a visitor could write any into the header.
    foreach (['0.0.0.0/0', '*', '**', 'REMOTE_ADDR', '10.0.0.3, REMOTE_ADDR'] as $everybody) {
        config(['trustedproxy.proxies' => $everybody]);
        $save()->assertSessionHasErrors('networks');
    }
    config(['trustedproxy.proxies' => '10.0.0.2']);
    $save()->assertSessionHasNoErrors();
    Request::setTrustedProxies([], Request::HEADER_X_FORWARDED_FOR);
});

it('is switched on from an address of an own network only when the person says that the server is used only there', function (string $ip) {
    $this->actingAs($this->emir)->withSession(['auth.password_confirmed_at' => time()]);
    $save = fn (array $more = []) => anAt($ip)->put('/admin/sign-in-networks', ['networks' => [['network' => $ip, 'name' => 'Office']], ...$more]);
    // A proxy without a header, or one shared address inside: everybody comes from there.
    $save()->assertSessionHasErrors(['networks' => __('core:sign_in_networks.proxy')]);
    $save(['internal' => false])->assertSessionHasErrors('networks');
    expect(app(AllowedNetworks::class)->list())->toBe([]);
    anAt($ip)->get('/admin/sign-in-networks')->assertInertia(fn ($page) => $page->where('internal', true));
    $save(['internal' => true])->assertSessionHasNoErrors();
    expect(AuditEntry::query()->where('action', 'core.sign_in_networks_changed')->sole()->contextData()['internal'])->toBeTrue();
    // An empty list needs no word about it.
    anAt($ip)->put('/admin/sign-in-networks', ['networks' => []])->assertSessionHasNoErrors();
})->with(['172.17.0.1', '100.64.0.9', '127.0.0.1', '169.254.1.1', 'fd00::5']);

it('warns the operator while a list counts and every proxy is believed', function () {
    $warned = fn (): bool => collect(app(Doctor::class)->run('http://localhost', false))->contains(fn (Finding $f): bool => $f->check === 'sign_in_networks_proxy' && ! $f->ok);
    Http::fake();
    config(['trustedproxy.proxies' => '*']);
    expect($warned())->toBeFalse();
    anOnly();
    expect($warned())->toBeTrue();
    config(['trustedproxy.proxies' => '10.0.0.2']);
    expect($warned())->toBeFalse();
});

it('answers from elsewhere as to a wrong password, and only the audit log tells the reason', function () {
    anOnly();
    $user = User::factory()->create(['locale' => 'en']);
    anAt('198.51.100.20');
    anSignIn($user->email, 'wrong')->assertRedirect();
    $wrong = anError();
    anSignIn($user->email)->assertRedirect();
    expect(anError())->toBe($wrong)->and(Auth::check())->toBeFalse();
    $entries = AuditEntry::query()->where('action', 'auth.login_failed')->orderBy('seq')->get();
    expect($entries->map(fn (AuditEntry $e): array => $e->contextData())->all())->toEqual([[], ['reason' => 'address']])->and($entries->last()?->ip_address)->toBe('198.51.100.20');

    anAt('203.0.113.9');
    anSignIn($user->email)->assertRedirect();
    expect(Auth::id())->toBe($user->id);
});

it('neither locks the office out nor tells a right password by the lock', function () {
    anOnly();
    $user = User::factory()->create(['locale' => 'en']);
    $said = function (string $email, string $password): array {
        $all = [];
        foreach (range(1, LoginThrottle::ATTEMPTS + 1) as $i) {
            $this->travel(1)->minutes();
            anSignIn($email, $password);
            $all[] = anError();
        }

        return $all;
    };
    anAt('198.51.100.20');
    $right = $said($user->email, 'password');
    app(LoginThrottle::class)->clear($user->email);
    expect($said($user->email, 'wrong'))->toBe($right)->and($said('nobody@example.test', 'wrong'))->toBe($right)->and(array_unique($right))->toHaveCount(2)
        // An administrator sees the lock from outside; nobody in the office has it.
        ->and(app(LoginThrottle::class)->accountLock($user->email))->toBeGreaterThan(0);
    anAt('203.0.113.9');
    anSignIn($user->email)->assertSessionHasNoErrors();
    expect(Auth::id())->toBe($user->id);
});

it('lets a customer in from the device used before while strangers outside use up the tries', function () {
    anOnly();
    $customer = User::factory()->create(['user_type' => 'portal', 'locale' => 'en']);
    anAt('198.51.100.20');
    $device = (string) anSignIn($customer->email)->getCookie('device')?->getValue();
    expect(Auth::id())->toBe($customer->id);
    $this->post(route('logout'));

    anAt('198.51.100.99');
    foreach (range(1, LoginThrottle::ATTEMPTS) as $i) {
        anSignIn($customer->email, 'wrong');
    }
    anSignIn($customer->email);
    expect(Auth::check())->toBeFalse();

    anAt('198.51.100.20')->withCookie('device', $device);
    anSignIn($customer->email)->assertSessionHasNoErrors();
    expect(Auth::id())->toBe($customer->id);
})->skip(fn (): bool => ! is_dir(base_path('ee/modules')), 'Needs the commercial editions');

it('shows an administrator the lock from outside and ends it, also after an earlier lock inside', function () {
    anOnly();
    $customer = User::factory()->create(['user_type' => 'portal', 'locale' => 'en']);
    $throttle = app(LoginThrottle::class);
    foreach (['203.0.113.9', '198.51.100.99'] as $from) {
        app()->instance('request', Request::create('/', server: ['REMOTE_ADDR' => $from]));
        foreach (range(1, LoginThrottle::ATTEMPTS) as $i) {
            $throttle->failed($customer->email);
        }
    }
    expect($throttle->availableIn($customer->email))->toBeGreaterThan(0);
    $throttle->lift($customer->email);
    expect($throttle->accountLock($customer->email))->toBe(0)->and($throttle->availableIn($customer->email))->toBe(0);
});

it('ends an open session outside, for this device only, and opens public pages as for anybody', function () {
    $user = User::factory()->create(['locale' => 'en', 'remember_token' => 'other-device']);
    $this->actingAs($user);
    anOnly();
    anAt('203.0.113.9')->get('/dashboard')->assertOk();
    anAt('198.51.100.20')->get('/dashboard')->assertRedirect(route('login'));
    expect(Auth::check())->toBeFalse()->and($user->refresh()->remember_token)->toBe('other-device');
    $this->actingAs($user);
    anAt('198.51.100.20')->get('/health')->assertOk();
    anAt('2001:db8:10::5')->get('/dashboard')->assertOk();
    anAt('::ffff:203.0.113.9')->get('/dashboard')->assertOk();
});

it('holds for tokens and tells the list by API', function () {
    anOnly();
    $secret = app(ApiTokens::class)->create($this->emir, 't', ['core:read', 'core:admin'], 30)['secret'];
    $ask = function (string $ip, string $path) use ($secret) {
        app('auth')->forgetGuards();

        return anAt($ip)->withToken($secret)->getJson("/api/v1/{$path}");
    };
    $ask('198.51.100.20', 'me')->assertForbidden();
    $ask('203.0.113.9', 'me')->assertOk();
    $ask('203.0.113.9', 'sign-in-networks')->assertOk()->assertExactJson(['data' => [['network' => '203.0.113.0/24', 'name' => 'Office'], ['network' => '2001:db8:10::/48', 'name' => 'Office']], 'switched_off' => false]);
});

it('does not hold customers with an account, but guests of the company', function () {
    anOnly();
    $customer = User::factory()->create(['user_type' => 'portal']);
    $guest = User::factory()->create();
    app(RoleManager::class)->assign($guest, Role::query()->where('key', 'external')->firstOrFail());
    $request = Request::create('/', server: ['REMOTE_ADDR' => '198.51.100.20']);
    expect(app(AllowedNetworks::class)->admits($customer->refresh(), $request))->toBeTrue()->and(app(AllowedNetworks::class)->admits($guest->refresh(), $request))->toBeFalse();
});

it('lets everybody in again when the operator says so', function () {
    anOnly();
    config(['projektrack.sign_in_addresses' => 'off']);
    $this->actingAs($this->emir);
    anAt('198.51.100.20')->get('/dashboard')->assertOk();
});

it('is for who may change the settings, with a password just entered', function () {
    $user = User::factory()->create();
    $this->actingAs($user)->get('/admin/sign-in-networks')->assertForbidden();
    $this->answersConfirmations = false;
    $this->actingAs($this->emir)->put('/admin/sign-in-networks', ['networks' => []])->assertRedirect(route('password.confirm'));
});

/** A visit as the proxy of the stack hands it on (S-1950): believed is the address the proxy adds, over IPv6 as over IPv4. */
function anThrough(string $visitor, string $claimed = ''): mixed
{
    config(['trustedproxy.proxies' => '172.31.240.10', 'projektrack.proxy_networks' => '172.31.240.0/24']);

    return test()->withServerVariables(['REMOTE_ADDR' => '172.31.240.10', 'HTTP_X_FORWARDED_FOR' => ltrim("{$claimed}, {$visitor}", ', ')]);
}

it('names the real address of a visitor over IPv6, whatever the visitor claims (S-1950)', function () {
    anThrough('2001:db8::25', '198.51.100.9');
    anSignIn($this->emir->email, 'wrong');
    Request::setTrustedProxies([], Request::HEADER_X_FORWARDED_FOR);
    expect(AuditEntry::query()->where('action', 'auth.login_failed')->sole()->ip_address)->toBe('2001:db8::25');
});

it('locks out the network of an address with wrong passwords and no other one (S-1950)', function () {
    anThrough('2001:db8:0:66::66');
    for ($i = 0; $i < 25; $i++) {
        anSignIn("nobody{$i}@example.test", 'wrong');
    }
    anSignIn('nobody@example.test', 'wrong')->assertTooManyRequests();
    // The same subscriber with another address of the own network.
    anThrough('2001:db8:0:66::67');
    anSignIn('nobody@example.test', 'wrong')->assertTooManyRequests();
    anThrough('2001:db8::25');
    anSignIn($this->emir->email)->assertRedirect(route('two-factor.login'));
    Request::setTrustedProxies([], Request::HEADER_X_FORWARDED_FOR);
});

it('does not switch the list on while the gateway hands visitors on under its own address (S-1950)', function () {
    $this->actingAs($this->emir)->withSession(['auth.password_confirmed_at' => time()]);
    anThrough('172.31.240.1');
    $this->get('/admin/sign-in-networks')->assertOk()->assertInertia(fn ($page) => $page->where('hidden', true));
    $this->put('/admin/sign-in-networks', ['networks' => [['network' => '172.31.240.1', 'name' => 'x']]])->assertSessionHasErrors(['networks' => __('core:sign_in_networks.proxy')]);
    anThrough('2001:db8::25');
    $this->get('/admin/sign-in-networks')->assertOk()->assertInertia(fn ($page) => $page->where('hidden', false)->where('own', '2001:db8::25'));
    Request::setTrustedProxies([], Request::HEADER_X_FORWARDED_FOR);
});
