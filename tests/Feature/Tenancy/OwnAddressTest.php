<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Api\ApiTokens;
use App\Authorization\RoleManager;
use App\Models\AuditEntry;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\TenantDomain;
use App\Models\TenantDomainClaim;
use App\Models\User;
use App\Notifications\AddressLost;
use App\Tenancy\DnsText;
use App\Tenancy\TenantContext;
use App\Tenancy\TenantUrls;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Inertia\Testing\AssertableInertia;

/*
 * S-1777: an organization proves a domain of its own and uses it as the address of its workspace.
 */

beforeEach(function () {
    $this->dns = new class extends DnsText
    {
        /** @var array<string, list<string>> */
        public array $entries = [];

        public function at(string $name): array
        {
            return $this->entries[$name] ?? [];
        }

        /** @var array<string, list<string>> */
        public array $servers = [];

        public function servers(string $name): array
        {
            return $this->servers[$name] ?? [];
        }
    };
    app()->instance(DnsText::class, $this->dns);
    $this->admin = addressUser('admin');
    $this->actingAs($this->admin)->withSession(['auth.password_confirmed_at' => time()]);
});

function addressUser(string $role): User
{
    $user = User::factory()->withTwoFactor()->create(['locale' => 'en']);
    app(RoleManager::class)->assign($user, Role::query()->where('key', $role)->firstOrFail());

    return $user;
}

/** Enters the address and makes the entry at the domain provider. */
function addressClaim(string $host): TenantDomainClaim
{
    test()->post('http://localhost/admin/addresses', ['host' => $host])->assertSessionHasNoErrors();
    $claim = TenantDomainClaim::query()->where('host', $host)->sole();
    test()->dns->entries['_verify.'.$host] = ['something else', $claim->proof()];

    return $claim;
}

it('opens the workspace at an own address only after the domain was proved', function () {
    $this->post('/admin/addresses', ['host' => ' https://Projects.My-Company.example/ '])->assertSessionHasNoErrors();
    $claim = TenantDomainClaim::query()->sole();
    expect($claim->host)->toBe('projects.my-company.example')->and(strlen($claim->token))->toBe(40);
    $this->get('/admin/addresses')->assertInertia(fn (AssertableInertia $page) => $page->component('admin/Addresses')
        ->where('addresses.0', fn ($a) => $a['host'] === 'localhost' && $a['primary'] && $a['current'])
        ->where('claims.0.entry', '_verify.projects.my-company.example')->where('claims.0.value', $claim->proof())->where('target', 'localhost'));
    // The value names neither the product nor the organization.
    expect($claim->proof())->toBe('verify='.$claim->token);

    $this->post("/admin/addresses/{$claim->id}/check")->assertSessionHasErrors('address');
    $this->get('http://projects.my-company.example/login')->assertNotFound();

    $this->dns->entries['_verify.projects.my-company.example'] = [$claim->proof()];
    $this->post("http://localhost/admin/addresses/{$claim->id}/check")->assertSessionHasNoErrors();
    $domain = TenantDomain::query()->where('host', 'projects.my-company.example')->sole();
    expect($domain->verified_at)->not->toBeNull()->and($domain->is_primary)->toBeFalse()->and(TenantDomainClaim::query()->count())->toBe(0)
        ->and(app(TenantUrls::class)->root($this->tenant))->toContain('://localhost');

    $this->post("/admin/addresses/{$domain->id}/primary")->assertSessionHasNoErrors();
    expect(TenantDomain::query()->where('is_primary', true)->pluck('host')->all())->toBe(['projects.my-company.example'])
        ->and(app(TenantUrls::class)->root($this->tenant))->toContain('://projects.my-company.example')
        ->and(AuditEntry::query()->where('action', 'like', 'tenant.address_%')->orderBy('id')->pluck('action')->all())->toBe(['tenant.address_entered', 'tenant.address_proved', 'tenant.address_primary']);
    auth()->logout();
    $this->get('http://projects.my-company.example/login')->assertOk();
});

it('leaves an address to whoever proves it, and a proved one to nobody else', function () {
    $other = Tenant::factory()->withDomain('other.test')->create();
    app(TenantContext::class)->run($other, fn () => TenantDomainClaim::query()->create(['host' => 'projects.my-company.example', 'token' => str_repeat('x', 40)]));

    $claim = addressClaim('projects.my-company.example');
    $this->post("/admin/addresses/{$claim->id}/check")->assertSessionHasNoErrors();
    app(TenantContext::class)->run($other, function () {
        expect(TenantDomain::query()->pluck('host')->all())->toBe(['other.test'])->and(TenantDomainClaim::query()->count())->toBe(1);
    });

    $this->post('/admin/addresses', ['host' => 'projects.my-company.example'])->assertSessionHasErrors('host');
    $this->post('/admin/addresses', ['host' => 'other.test'])->assertSessionHasErrors('host');
    // Somebody was faster: the entry is there, the address is taken.
    $late = addressClaim('late.my-company.example');
    app(TenantContext::class)->run($other, fn () => TenantDomain::query()->create(['host' => 'late.my-company.example', 'verified_at' => now()]));
    $this->post("/admin/addresses/{$late->id}/check")->assertSessionHasErrors('address');

    // Nothing of another workspace can be reached.
    [$theirs, $open] = app(TenantContext::class)->run($other, fn () => [TenantDomain::query()->where('host', 'other.test')->sole()->id, TenantDomainClaim::query()->sole()->id]);
    $this->post("/admin/addresses/{$theirs}/primary")->assertNotFound();
    $this->post("/admin/addresses/{$open}/check")->assertNotFound();
    $this->delete("/admin/addresses/{$theirs}")->assertNotFound();
    $this->delete("/admin/addresses/{$open}")->assertNotFound();
});

it('refuses what is no address of a domain', function (string $host) {
    $this->post('/admin/addresses', ['host' => $host])->assertSessionHasErrors('host');
    expect(TenantDomainClaim::query()->count())->toBe(0);
})->with(['', 'intranet', '10.0.0.1', 'app.example.test:8080', 'app.example.test/login', '*.example.test', 'a b.example.test', str_repeat('a', 60).'.'.str_repeat('b', 60).'.'.str_repeat('c', 60).'.'.str_repeat('d', 60).'.example', '_verify.example.test']);

it('writes an address with letters of a language as the network knows it', function () {
    $this->post('/admin/addresses', ['host' => 'müller.example'])->assertSessionHasNoErrors();
    expect(TenantDomainClaim::query()->sole()->host)->toBe('xn--mller-kva.example');
});

it('removes an address at once, but never the main one or the one in use', function () {
    $claim = addressClaim('projects.my-company.example');
    $this->post("/admin/addresses/{$claim->id}/check");
    $domain = TenantDomain::query()->where('host', 'projects.my-company.example')->sole();
    $main = TenantDomain::query()->where('host', 'localhost')->sole();

    $this->delete("/admin/addresses/{$main->id}")->assertSessionHasErrors('address');
    $this->post("/admin/addresses/{$domain->id}/primary");
    $this->delete("/admin/addresses/{$main->id}")->assertSessionHasErrors('address');
    $this->delete("/admin/addresses/{$domain->id}")->assertSessionHasErrors('address');
    $this->post("/admin/addresses/{$main->id}/primary");
    $this->delete("/admin/addresses/{$domain->id}")->assertSessionHasNoErrors();
    $this->get('http://projects.my-company.example/login')->assertNotFound();

    $open = addressClaim('second.my-company.example');
    $this->delete("http://localhost/admin/addresses/{$open->id}")->assertSessionHasNoErrors();
    expect(TenantDomainClaim::query()->count())->toBe(0)->and(TenantDomain::query()->pluck('host')->all())->toBe(['localhost']);
});

it('is for who manages the settings, and holds ten addresses at most', function () {
    $employee = addressUser('employee');
    $this->actingAs($employee)->get('/admin/addresses')->assertForbidden();
    $this->post('/admin/addresses', ['host' => 'a.example.test'])->assertForbidden();

    $this->actingAs($this->admin);
    foreach (range(1, 9) as $i) {
        TenantDomainClaim::query()->create(['host' => "a{$i}.example.test", 'token' => str_repeat('x', 40)]);
    }
    $this->post('/admin/addresses', ['host' => 'one-more.example.test'])->assertSessionHasErrors('host');
});

it('answers the web server only for proved addresses of active workspaces, and nobody else', function () {
    $claim = addressClaim('projects.my-company.example');
    $ask = fn (string $host, string $key = 'synthetic-key') => $this->get('http://app/certificate?key='.$key.'&domain='.$host)->status();
    // Not set up.
    expect($ask('localhost'))->toBe(404)->and($ask('localhost', ''))->toBe(404);

    config(['projektrack.certificate_key' => 'synthetic-key', 'app.url' => 'https://localhost']);
    expect([$ask('localhost'), $ask('LOCALHOST'), $ask('localhost', 'wrong'), $ask('projects.my-company.example'), $ask('unknown.example'), $ask('')])->toBe([200, 200, 404, 404, 404, 404]);
    config(['app.url' => 'http://localhost']);
    $this->post("http://localhost/admin/addresses/{$claim->id}/check")->assertSessionHasNoErrors();
    expect($ask('projects.my-company.example'))->toBe(200);
    $this->tenant->update(['status' => 'suspended']);
    expect($ask('projects.my-company.example'))->toBe(404);
});

it('does the same over the API', function () {
    app(RoleManager::class)->grant(Role::query()->where('key', 'admin')->firstOrFail(), ['core.api_tokens.manage']);
    app()->forgetScopedInstances();
    $call = function (array $scopes) {
        app('auth')->forgetGuards();

        return test()->withToken(app(ApiTokens::class)->create(test()->admin, 't', $scopes, 30)['secret']);
    };
    $call(['core:read'])->getJson('/api/v1/addresses')->assertForbidden();
    $id = $call(['core:admin'])->postJson('/api/v1/addresses', ['host' => 'projects.my-company.example'])->assertCreated()->json('id');
    $claim = TenantDomainClaim::query()->sole();
    $call(['core:admin'])->getJson('/api/v1/addresses')->assertOk()->assertJsonPath('claims.0.id', $id)->assertJsonPath('claims.0.value', $claim->proof());
    $call(['core:admin'])->postJson("/api/v1/addresses/{$id}/check")->assertUnprocessable()->assertJsonValidationErrors('address');
    $this->dns->entries['_verify.projects.my-company.example'] = [$claim->proof()];
    $domain = $call(['core:admin'])->postJson("/api/v1/addresses/{$id}/check")->assertOk()->json('id');
    // Links in mails lead to the main address: only a person with a fresh password changes it.
    $call(['core:admin'])->postJson("/api/v1/addresses/{$domain}/primary")->assertNotFound();
    $call(['core:admin'])->deleteJson("/api/v1/addresses/{$domain}")->assertNoContent();
});

// Security review of S-1777.

it('asks for the password again before the main address changes', function () {
    $main = TenantDomain::query()->sole();
    $this->answersConfirmations = false;
    $this->flushSession()->actingAs($this->admin)->withSession(['auth.password_confirmed_at' => time()]);
    $this->post("/admin/addresses/{$main->id}/primary")->assertRedirect(route('password.confirm'));
});

it('looks for one entry at a time, and proves ten addresses a day at most', function () {
    $claim = addressClaim('projects.my-company.example');
    $lock = Cache::lock("address-check:{$this->tenant->id}", 60);
    expect($lock->get())->toBeTrue();
    $this->post("/admin/addresses/{$claim->id}/check")->assertStatus(429);
    $lock->release();
    RateLimiter::increment("address-proved:{$this->tenant->id}", 86_400, 10);
    $this->post("/admin/addresses/{$claim->id}/check")->assertStatus(429);
    expect(TenantDomain::query()->count())->toBe(1);
});

it('tells browsers about other hosts of a domain only at the address of the installation', function () {
    config(['app.url' => 'https://localhost']);
    expect($this->get('https://localhost/login')->headers->get('Strict-Transport-Security'))->toContain('includeSubDomains');
    TenantDomain::query()->create(['host' => 'my-company.example', 'verified_at' => now()]);
    expect($this->get('https://my-company.example/login')->headers->get('Strict-Transport-Security'))->toBe('max-age=31536000');
});

it('answers the question about certificates like any unknown path', function () {
    $body = fn (string $url): string => (string) $this->get($url)->assertNotFound()->getContent();
    expect($body('http://unknown.example/certificate'))->toBe($body('http://unknown.example/x'));
    config(['projektrack.certificate_key' => 'synthetic-key']);
    expect($body('http://unknown.example/certificate?key=x&domain=localhost'))->toBe($body('http://unknown.example/x'));
});

it('lets the operator free an address whose domain changed hands', function () {
    TenantDomain::query()->where('host', 'localhost')->update(['is_primary' => false]);
    TenantDomain::query()->create(['host' => 'my-company.example', 'kind' => 'custom', 'is_primary' => true, 'verified_at' => now()]);
    $this->artisan('projektrack:tenant:release-address', ['host' => 'nobody.example'])->assertFailed();
    $this->artisan('projektrack:tenant:release-address', ['host' => 'my-company.example'])->assertSuccessful();
    app(TenantContext::class)->set($this->tenant);
    expect(TenantDomain::query()->sole()->only(['host', 'is_primary']))->toBe(['host' => 'localhost', 'is_primary' => true])
        ->and(AuditEntry::query()->where('action', 'tenant.address_removed')->sole()->contextData())->toBe(['host' => 'my-company.example']);
    // The last one stays: the workspace would be lost.
    $this->artisan('projektrack:tenant:release-address', ['host' => 'localhost'])->assertFailed();
});

it('tells the administrators once when an own address leads to another server (S-1780, SGN-4)', function (bool $asText) {
    foreach (['good.my-company.example', 'lost.my-company.example'] as $host) {
        $this->post('http://localhost/admin/addresses/'.addressClaim($host)->id.'/check')->assertSessionHasNoErrors();
    }
    $count = TenantDomain::query()->count();
    Notification::fake();
    // Without its own name in the DNS the server cannot tell.
    Artisan::call('projektrack:addresses:look');
    Notification::assertNothingSent();
    $this->dns->servers = ['localhost' => ['93.184.215.14'], 'good.my-company.example' => ['93.184.215.14', '2606:2800::1'], 'lost.my-company.example' => ['93.184.215.99']];
    Artisan::call('projektrack:addresses:look');
    // One look can be a name server that did not answer.
    Notification::assertNothingSent();
    if ($asText) {
        // A cache on another server gives a number back as text.
        $key = 'address-lost:'.TenantDomain::query()->where('host', 'lost.my-company.example')->sole()->id;
        Cache::put($key, (string) Cache::get($key), 3600);
    }
    Artisan::call('projektrack:addresses:look');
    Artisan::call('projektrack:addresses:look');
    Notification::assertSentToTimes($this->admin, AddressLost::class, 1);
    Notification::assertSentTo($this->admin, AddressLost::class, fn (AddressLost $n): bool => $n->arguments() === ['host' => 'lost.my-company.example']);
    expect(TenantDomain::query()->count())->toBe($count)->and(AuditEntry::query()->where('action', 'tenant.address_lost')->count())->toBe(1);
})->with([false, true]);
