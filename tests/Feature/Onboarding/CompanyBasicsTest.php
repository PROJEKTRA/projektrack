<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Api\ApiTokens;
use App\Authorization\RoleManager;
use App\Models\AuditEntry;
use App\Models\Role;
use App\Models\User;
use App\Modules\TenantModules;
use App\Settings\CompanyBasics;
use App\Settings\Settings;
use Inertia\Testing\AssertableInertia;
use Modules\Rates\Domain\Rates;

/*
 * S-1787: country, currency, language, time zone and VAT status on one page.
 */

beforeEach(function () {
    foreach (['invoices', 'rates'] as $module) {
        app(TenantModules::class)->enable($module);
    }
    $this->admin = User::factory()->withTwoFactor()->create(['locale' => 'en']);
    app(RoleManager::class)->assign($this->admin, Role::query()->where('key', 'admin')->firstOrFail());
    app()->forgetScopedInstances();
    $this->withSession(['auth.password_confirmed_at' => now()->getTimestamp()])->actingAs($this->admin);
});

/** @return array<string, string> */
function basicsOf(string $country, string $currency, string $zone): array
{
    return ['country' => $country, 'currency' => $currency, 'default_locale' => 'en', 'timezone' => $zone, 'vat_status' => 'small_business'];
}

it('shows what is known, and what another country would start with', function () {
    $this->get('/setup/basics')->assertOk()->assertInertia(fn (AssertableInertia $p) => $p->component('admin/Basics', false)
        ->where('values.country', $this->tenant->country_code)->where('values.currency', $this->tenant->base_currency)
        ->where('values.timezone', $this->tenant->timezone)->where('values.vat_status', 'registered')
        ->where('locked', ['country' => null, 'currency' => null])
        ->where('suggestions.DE', ['currency' => 'EUR', 'timezone' => 'Europe/Berlin'])
        ->where('suggestions.US', ['currency' => 'USD', 'timezone' => 'America/New_York'])
        ->where('questions.0.name', 'vat_status'));
});

it('saves all five answers, writes them down and ends the step', function () {
    expect(app(CompanyBasics::class)->checked())->toBeFalse();

    $this->put('/setup/basics', basicsOf('DE', 'EUR', 'Europe/Berlin'))->assertRedirect('/setup')->assertSessionHasNoErrors();

    $tenant = $this->tenant->fresh();
    expect([$tenant?->country_code, $tenant?->base_currency, $tenant?->default_locale, $tenant?->timezone])->toBe(['DE', 'EUR', 'en', 'Europe/Berlin'])
        ->and(app(Settings::class)->get('invoices.vat_status'))->toBe('small_business')
        ->and(app(CompanyBasics::class)->checked())->toBeTrue();
    $keys = AuditEntry::query()->where('action', 'settings.changed')->get()->flatMap(fn (AuditEntry $e) => $e->contextData()['keys'])->all();
    expect($keys)->toContain('country', 'currency', 'timezone', 'vat_status');
    expect(array_column($this->get('/setup')->inertiaProps('steps'), 'done', 'label')['core:dashboard.step.basics'])->toBeTrue();
});

it('changes only what is sent and keeps other settings', function () {
    app(Settings::class)->save('invoices', ['legal_name' => 'Primjer d.o.o.'], $this->admin, only: true);

    $this->tenant->update(['country_code' => 'BA']);
    $this->put('/setup/basics', ['vat_status' => 'not_registered'])->assertSessionHasNoErrors();

    expect(app(Settings::class)->get('invoices.legal_name'))->toBe('Primjer d.o.o.')
        ->and(app(Settings::class)->get('invoices.vat_status'))->toBe('not_registered')
        ->and($this->tenant->fresh()?->country_code)->toBe('BA');
});

it('refuses another currency once there is a rate, and changes nothing else with it', function () {
    app(Rates::class)->add('tenant', null, '80', $this->tenant->base_currency, '2026-01-01', $this->admin);
    $other = $this->tenant->base_currency === 'EUR' ? 'USD' : 'EUR';

    $this->put('/setup/basics', basicsOf('DE', $other, 'Europe/Berlin'))->assertSessionHasErrors('currency');

    expect($this->tenant->fresh()?->only(['country_code', 'base_currency', 'timezone']))->toBe($this->tenant->only(['country_code', 'base_currency', 'timezone']))
        ->and(app(Settings::class)->get('invoices.vat_status'))->toBe('registered');
    $this->get('/setup/basics')->assertInertia(fn (AssertableInertia $p) => $p->where('locked.country', null)->where('locked.currency', fn (?string $why) => is_string($why)));
});

it('refuses what is no country, no offered currency or no time zone', function (array $input, string $field) {
    $this->put('/setup/basics', $input)->assertSessionHasErrors($field);
})->with([[['country' => 'ZZ'], 'country'], [['currency' => 'XXX'], 'currency'], [['timezone' => 'Moon/Base'], 'timezone'], [['vat_status' => 'maybe'], 'vat_status'], [['country' => ''], 'country']]);

it('does not ask for the VAT status without invoices', function () {
    app(TenantModules::class)->disable('invoices');
    app()->forgetScopedInstances();

    $this->get('/setup/basics')->assertInertia(fn (AssertableInertia $p) => $p->where('questions', [])->missing('values.vat_status'));
    $this->put('/setup/basics', ['vat_status' => 'small_business'])->assertSessionHasNoErrors();
});

it('is only for who may set the company up', function () {
    $employee = User::factory()->withTwoFactor()->create();
    app(RoleManager::class)->assign($employee, Role::query()->where('key', 'employee')->firstOrFail());
    app()->forgetScopedInstances();

    $this->actingAs($employee)->get('/setup/basics')->assertForbidden();
    $this->put('/setup/basics', ['country' => 'DE'])->assertForbidden();
});

it('answers over the API with the same rules', function () {
    $token = app(ApiTokens::class)->create($this->admin, 'Setup', ['core:admin'])['secret'];
    auth()->logout();

    $this->withToken($token)->getJson('/api/v1/company')->assertOk()->assertJsonPath('values.country', $this->tenant->country_code);
    $this->patchJson('/api/v1/company', ['country' => 'US', 'currency' => 'USD', 'timezone' => 'America/Chicago'])->assertOk()->assertJsonPath('values.timezone', 'America/Chicago');
    app(Rates::class)->add('tenant', null, '80', 'USD', '2026-01-01', $this->admin);
    $this->patchJson('/api/v1/company', ['currency' => 'EUR'])->assertUnprocessable()->assertJsonValidationErrors('currency');
    expect($this->tenant->fresh()?->base_currency)->toBe('USD');
});
