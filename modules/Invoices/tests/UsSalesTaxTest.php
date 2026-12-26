<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Authorization\RoleManager;
use App\Models\Role;
use App\Models\User;
use App\Modules\TenantModules;
use App\Settings\Settings;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia;
use Laravel\Sanctum\Sanctum;
use Modules\Crm\Domain\Companies;
use Modules\Crm\Domain\Company;
use Modules\Crm\Domain\ExemptionCertificate;
use Modules\Invoices\Domain\Invoice;
use Modules\Invoices\Domain\Invoices;
use Modules\Invoices\Domain\Ledger;
use Modules\Invoices\Domain\SalesTaxes;
use Modules\Invoices\Domain\SalesTaxRate;

/*
 * PRD-US-02 sales tax, PRD-US-03 statement of account, PRD-US-05 export. All
 * names, places and rates are made up.
 */

beforeEach(function () {
    $this->travelTo('2026-11-05 15:00:00');
    $this->tenant->update(['country_code' => 'US', 'base_currency' => 'USD', 'timezone' => 'America/New_York']);
    app(TenantModules::class)->enable('invoices');
    $this->admin = User::factory()->withTwoFactor()->create(['locale' => 'en']);
    app(RoleManager::class)->assign($this->admin, Role::query()->where('key', 'admin')->firstOrFail());
    $this->withSession(['auth.password_confirmed_at' => time()]);
    app(Settings::class)->save('invoices', ['legal_name' => 'Synthetic Seller LLC', 'street' => '1 Test St', 'postal_code' => '10001', 'city' => 'Testville', 'region' => 'New York', 'tax_number' => '00-0000000', 'vat_status' => 'registered', 'bank' => 'Test Bank', 'contact' => 'billing@example.test', 'legal_texts_confirmed' => true], $this->admin);
    app()->forgetScopedInstances();
    foreach ([['state', 'New York', null, 40_000], ['city', 'Testville', '100', 45_000], ['special', 'Transit district', '10001 10002', 3_750]] as [$level, $name, $codes, $ppm]) {
        app(SalesTaxes::class)->add(['state' => 'NY', 'level' => $level, 'name' => $name, 'postal_codes' => $codes, 'rate_ppm' => $ppm, 'taxes_services' => false, 'valid_from' => '2026-01-01'], $this->admin);
    }
    $this->company = usCompany();
});

function usCompany(string $region = 'NY', string $zip = '10001-1234', string $status = 'domestic'): Company
{
    return app(Companies::class)->create([
        'company' => ['name' => 'Synthetic Customer Inc', 'kind' => 'customer', 'document_locale' => 'en', 'currency' => 'USD', 'payment_days' => 30, 'einvoice_format' => 'pdf'],
        'tax' => ['tax_status' => $status, 'country_code' => 'US', 'vat_id' => null],
        'address' => ['line1' => '2 Test St', 'city' => 'Testville', 'region' => $region, 'postal_code' => $zip, 'country_code' => 'US'],
    ], test()->admin);
}

/** @param array<string, string> $lines price by tax class */
function usDraft(array $lines, ?Company $company = null): Invoice
{
    return app(Invoices::class)->draft(($company ?? test()->company)->id, '2026-10-01', '2026-10-31', array_map(
        fn (string $class, string $price): array => ['description' => 'Item', 'quantity' => '1', 'unit' => 'piece', 'unit_price' => $price, 'rate_class' => $class],
        array_keys($lines), $lines,
    ), test()->admin);
}

it('adds the taxes of state, city and district and leaves services free', function () {
    $invoice = app(Invoices::class)->finalizeUnseen(usDraft(['goods' => '99.99', 'standard' => '500']), $this->admin);
    $group = collect($invoice->content()['groups'])->firstWhere('case', 'US_SALES_TAX');

    // 8.875 % of 99.99 is 8.8741; the parts add up to the tax of the document.
    expect([$invoice->net_minor, $invoice->tax_minor, $invoice->gross_minor])->toBe([59999, 887, 60886])
        ->and($group['rate_ppm'])->toBe(88_750)
        ->and(array_sum(array_column($group['parts'], 'tax_minor')))->toBe(887)
        ->and(app(Ledger::class)->salesTax('2026-01-01', '2026-12-31'))->toHaveCount(3)
        ->and(array_sum(array_column(app(Ledger::class)->salesTax('2026-01-01', '2026-12-31'), 'tax_minor')))->toBe(887);
});

it('writes the exact rate on an e-invoice and keeps what is outside the tax on its own', function () {
    $this->company->update(['einvoice_format' => 'zugferd']);
    $invoice = app(Invoices::class)->finalizeUnseen(usDraft(['goods' => '20000']), $this->admin)->refresh();
    expect($invoice->tax_minor)->toBe(177_500)->and($invoice->content()['xml'])->toContain('<ram:RateApplicablePercent>8.875</ram:RateApplicablePercent>');

    // The service is not taxed in this state: one document can not hold both (BR-O-11).
    expect(fn () => app(Invoices::class)->finalizeUnseen(usDraft(['goods' => '1000', 'standard' => '500']), $this->admin))
        ->toThrow(ValidationException::class, __('invoices:einvoice.outside_mixed'));
});

it('taxes services where the state does, from the day it does', function () {
    app(SalesTaxes::class)->add(['state' => 'NY', 'level' => 'state', 'name' => 'New York', 'postal_codes' => null, 'rate_ppm' => 40_000, 'taxes_services' => true, 'valid_from' => '2026-10-15'], $this->admin);

    expect(app(Invoices::class)->preview(usDraft(['standard' => '100']))['totals']?->taxMinor)->toBe(888);
});

it('charges nothing without nexus and asks for the state when it is missing', function () {
    expect(app(Invoices::class)->preview(usDraft(['goods' => '100'], usCompany('CA', '90001')))['totals']?->taxMinor)->toBe(0)
        ->and(app(Invoices::class)->preview(usDraft(['goods' => '100'], usCompany('Nowhere')))['problems'])->toContain('tax_us_state');
});

it('taxes at the ship to address and keeps the purchase order', function () {
    $draft = usDraft(['goods' => '100']);
    app(Invoices::class)->setReferences($draft, ['po_number' => 'PO-77', 'ship_to' => ['line1' => '3 Test St', 'line2' => null, 'postal_code' => '14000', 'city' => 'Elsewhere', 'region' => 'New York', 'country_code' => 'US']], $this->admin);
    $invoice = app(Invoices::class)->finalizeUnseen($draft->refresh(), $this->admin);

    expect($invoice->tax_minor)->toBe(400)
        ->and($invoice->content()['po_number'])->toBe('PO-77')
        ->and($invoice->content()['ship_to']['city'])->toBe('Elsewhere');
});

it('exempts a customer only with a valid certificate', function () {
    $company = usCompany(status: 'exempt');
    $draft = usDraft(['goods' => '100'], $company);
    expect(app(Invoices::class)->preview($draft)['problems'])->toContain('tax_certificate_missing');

    ExemptionCertificate::query()->create(['company_id' => $company->id, 'state' => 'NY', 'number' => 'X-1', 'reason' => 'Resale', 'valid_from' => '2026-01-01', 'valid_to' => '2026-12-31']);
    expect(app(Invoices::class)->preview($draft)['totals']?->taxMinor)->toBe(0);
});

it('keeps the account of a customer and exports it balanced', function () {
    $invoice = app(Invoices::class)->finalizeUnseen(usDraft(['goods' => '100']), $this->admin);
    app(Invoices::class)->pay($invoice, '2026-11-05', 5000, null, $this->admin);

    $account = app(Ledger::class)->statement($this->company->id, '2026-11-01', '2026-11-30')[0];
    expect([$account['opening_minor'], $account['closing_minor'], array_column($account['entries'], 'balance_minor')])->toBe([0, 5888, [10888, 5888]])
        ->and(app(Ledger::class)->statement($this->company->id, '2026-12-01', '2026-12-31')[0]['opening_minor'])->toBe(5888);

    $sum = 0;
    foreach (explode("\r\n", app(Ledger::class)->iif('2026-01-01', '2026-12-31')) as $line) {
        $cells = explode("\t", $line);
        $sum += in_array($cells[0], ['TRNS', 'SPL'], true) ? (int) round((float) $cells[5] * 100) : 0;
    }
    expect($sum)->toBe(0);
    $this->actingAs($this->admin)->get(route('invoices.accounting.statement', ['company_id' => $this->company->id]))->assertOk()->assertHeader('Content-Type', 'application/pdf');
    $this->get(route('invoices.accounting.export', ['format' => 'csv']))->assertOk();
});

it('starts the fiscal year in the chosen month', function () {
    expect(app(Ledger::class)->fiscalYearStart('2026-11-05'))->toBe('2026-01-01');
    $settings = app(Settings::class);
    $settings->save('core', [...$settings->values('core'), 'fiscal_year_start' => 7], $this->admin);
    app()->forgetScopedInstances();

    expect(app(Ledger::class)->fiscalYearStart('2026-11-05'))->toBe('2026-07-01')
        ->and(app(Ledger::class)->fiscalYearStart('2026-06-30'))->toBe('2025-07-01');
});

it('keeps rates by web and API, only for those who may', function () {
    $this->actingAs($this->admin)->post(route('invoices.sales_tax.store'), ['state' => 'NJ', 'level' => 'state', 'name' => 'New Jersey', 'rate' => '6.625', 'valid_from' => '2026-01-01'])->assertRedirect();
    $rate = SalesTaxRate::query()->where('state', 'NJ')->sole();
    expect($rate->rate_ppm)->toBe(66_250);
    $this->get(route('invoices.sales_tax.index'))->assertInertia(fn (AssertableInertia $p) => $p->component('Invoices::SalesTax', false)->has('rates', 4));
    expect(fn () => app(SalesTaxes::class)->add(['state' => 'NJ', 'level' => 'state', 'name' => 'New Jersey', 'postal_codes' => null, 'rate_ppm' => 1, 'taxes_services' => false, 'valid_from' => '2026-01-01'], $this->admin))->toThrow(ValidationException::class);

    $viewer = User::factory()->withTwoFactor()->create();
    app(RoleManager::class)->assign($viewer, Role::query()->where('key', 'employee')->firstOrFail());
    auth()->logout();
    $this->flushSession()->actingAs($viewer)->post(route('invoices.sales_tax.store'), [])->assertForbidden();
    Sanctum::actingAs($this->admin, ['invoices:read']);
    $this->getJson(route('api.v1.invoices.sales_tax.index'))->assertOk()->assertJsonCount(4, 'data');
    $this->postJson(route('api.v1.invoices.sales_tax.store'), [])->assertForbidden();
});

it('takes the tax out of prices entered with it', function () {
    $draft = usDraft(['goods' => '108.88', 'exempt' => '50']);
    app(Invoices::class)->taxOutOfPrices($draft, $this->admin);

    $totals = app(Invoices::class)->preview($draft->refresh())['totals'];
    expect([$totals?->netMinor, $totals?->grossMinor()])->toBe([15000, 15888]);
});
