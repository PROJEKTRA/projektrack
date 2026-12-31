<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Api\ApiTokens;
use App\Authorization\Permissions;
use App\Authorization\RoleManager;
use App\Branding\Brand;
use App\Licensing\InstanceId;
use App\Licensing\InstanceLicense;
use App\Licensing\LicenseToken;
use App\Models\AuditEntry;
use App\Models\BrandProfile;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Inertia\Testing\AssertableInertia;

/*
 * S-1884: own addresses for help, legal notice, privacy and terms, and the
 * line of the maker, which only the right license switches off.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-02T10:00:00Z'));
    $this->file = sys_get_temp_dir().'/instance-id-'.bin2hex(random_bytes(6));
    app()->bind(InstanceId::class, fn () => new InstanceId($this->file));
    $this->pair = sodium_crypto_sign_keypair();
    config(['license-keys.keys' => [['kid' => 'k', 'public_key' => base64_encode(sodium_crypto_sign_publickey($this->pair)), 'valid_from' => '2026-11-01T00:00:00Z', 'valid_until' => '2028-12-31T00:00:00Z', 'status' => 'active']]]);
    $this->lena = User::factory()->withTwoFactor()->create(['name' => 'Lena', 'locale' => 'en']);
    app(RoleManager::class)->assign($this->lena, Role::query()->where('key', 'admin')->firstOrFail());
});

afterEach(fn () => @unlink($this->file));

/** @param list<string> $addons */
function linksLicense(string $edition, array $addons): void
{
    app(InstanceLicense::class)->install(LicenseToken::encode([
        'addons' => $addons, 'features' => [], 'binding' => ['domains' => ['localhost'], 'instance_id' => app(InstanceId::class)->get()],
        'customer' => ['id' => 'lc_1', 'name' => 'Demo d.o.o.'], 'edition' => $edition, 'plan' => 'synthetic',
        'issued_at' => '2026-12-01T09:00:00Z', 'not_before' => '2026-12-01T00:00:00Z', 'expires_at' => '2027-12-01T00:00:00Z',
        'grace' => ['expiry_days' => 14], 'iss' => 'projektra-licensing', 'kid' => 'k', 'license_id' => 'lic_01JD8QA2H6W4C8E0G2J4L6N8Q0',
        'seats' => ['full' => 12, 'light' => 5], 'serial' => 1, 'status' => 'active', 'v' => 1,
    ], sodium_crypto_sign_secretkey(test()->pair)));
    app()->forgetInstance(InstanceLicense::class);
    app()->forgetScopedInstances();
}

/** Whether the line of the maker is there for people. */
function makerLine(): bool
{
    app()->forgetInstance(InstanceLicense::class);
    app()->forgetScopedInstances();

    return app(Brand::class)->current()['poweredBy'];
}

function linksToken(User $by): array
{
    app(Permissions::class)->flush();
    app()->forgetScopedInstances();
    $secret = app(ApiTokens::class)->create($by, 'links', ['core:admin'], 30)['secret'];
    app('auth')->forgetGuards();

    return ['Authorization' => "Bearer {$secret}"];
}

const OWN_LINKS = ['legal_notice_url' => 'https://example.com/notice', 'privacy_url' => 'https://example.com/privacy', 'terms_url' => 'https://example.com/terms', 'help_address' => 'help@example.com'];

it('S-1884 takes addresses with https, for help also an e-mail address, all of them optional', function () {
    $this->actingAs($this->lena)->post('/admin/brand', OWN_LINKS)->assertSessionHasNoErrors();
    expect(BrandProfile::query()->firstOrFail()->only(array_keys(OWN_LINKS)))->toBe(OWN_LINKS)
        ->and(AuditEntry::query()->where('action', 'branding.changed')->latest('seq')->firstOrFail()->contextData()['fields'])->toEqualCanonicalizing(array_keys(OWN_LINKS));
    $this->post('/admin/brand', ['help_address' => 'https://example.com/help'])->assertSessionHasNoErrors();
    expect(BrandProfile::query()->firstOrFail()->help_address)->toBe('https://example.com/help');
    $this->post('/admin/brand', array_fill_keys(array_keys(OWN_LINKS), ''))->assertSessionHasNoErrors();
    expect(array_filter(BrandProfile::query()->firstOrFail()->only(array_keys(OWN_LINKS))))->toBe([]);
});

it('S-1884 refuses any other address', function (string $field, string $address) {
    $this->actingAs($this->lena)->post('/admin/brand', [$field => $address])->assertSessionHasErrors($field);
})->with([
    ['legal_notice_url', 'http://example.com'], ['privacy_url', 'javascript:alert(1)'], ['terms_url', 'help@example.com'], ['terms_url', '//example.com'],
    ['help_address', 'http://example.com'], ['help_address', 'javascript://example.com/%0aalert(1)'], ['help_address', 'example'], ['legal_notice_url', 'https://example.com/'.str_repeat('a', 500)],
]);

it('S-1884 gives the addresses to the sign-in and to everybody signed in, help only after it', function () {
    // Nor does anybody outside learn which license the company has.
    $this->get('/login')->assertInertia(fn (AssertableInertia $page) => $page->where('brand.links', ['help' => null, 'legalNotice' => null, 'privacy' => null, 'terms' => null])->missing('brand.poweredBy'));
    BrandProfile::query()->create(OWN_LINKS);
    app()->forgetScopedInstances();
    $this->get('/login')->assertHeader('Referrer-Policy', 'no-referrer')->assertInertia(fn (AssertableInertia $page) => $page
        ->where('brand.links', ['help' => null, 'legalNotice' => OWN_LINKS['legal_notice_url'], 'privacy' => OWN_LINKS['privacy_url'], 'terms' => OWN_LINKS['terms_url']]));
    app()->forgetScopedInstances();
    $this->actingAs($this->lena)->get('/about')->assertInertia(fn (AssertableInertia $page) => $page->where('brand.links.help', 'help@example.com'));

    // Another company has none of them.
    $other = Tenant::factory()->create();
    app()->forgetScopedInstances();
    app(TenantContext::class)->run($other, fn () => expect(array_filter(app(Brand::class)->current()['links']))->toBe([]));
});

it('S-1884 switches the line of the maker off with the right license', function (string $edition, array $addons) {
    linksLicense($edition, $addons);
    $this->actingAs($this->lena)->get('/admin/brand')->assertInertia(fn (AssertableInertia $page) => $page->where('showPoweredBy', true));
    $this->post('/admin/brand', ['show_powered_by' => false])->assertSessionHasNoErrors();
    expect(makerLine())->toBeFalse();
    $this->get('/about')->assertInertia(fn (AssertableInertia $page) => $page->where('poweredBy', null)
        // What stays in every edition.
        ->where('licenses.program', 'AGPL-3.0-only')->where('licenses.parts', fn ($parts): bool => collect($parts)->firstWhere('license', 'MIT') !== null)->has('licensor.name'));
    expect(AuditEntry::query()->where('action', 'branding.changed')->latest('seq')->firstOrFail()->contextData()['fields'])->toBe(['show_powered_by']);

    // In its time of grace the license still counts; after it the line is back, and the switch is gone.
    $this->travelTo(CarbonImmutable::parse('2027-12-10T10:00:00Z'));
    expect(makerLine())->toBeFalse();
    $this->travelTo(CarbonImmutable::parse('2027-12-20T10:00:00Z'));
    expect(makerLine())->toBeTrue();
})->with([['enterprise', []], ['business', ['white_label']]]);

it('S-1884 has no switch without that license, and the API says why', function (?string $edition) {
    if ($edition !== null) {
        linksLicense($edition, []);
    }
    $this->actingAs($this->lena)->get('/admin/brand')->assertInertia(fn (AssertableInertia $page) => $page->where('showPoweredBy', null));
    $this->post('/admin/brand', ['show_powered_by' => false])->assertSessionHasErrors('show_powered_by');
    $token = linksToken($this->lena);
    $this->putJson('/api/v1/brand', ['show_powered_by' => false], $token)->assertUnprocessable()->assertJsonValidationErrors(['show_powered_by' => 'Enterprise']);
    expect(makerLine())->toBeTrue();
    // The addresses need no license.
    $this->putJson('/api/v1/brand', OWN_LINKS, $token)->assertOk()->assertJson([...OWN_LINKS, 'show_powered_by' => true]);
})->with([[null], ['business']]);
