<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Authorization\RoleManager;
use App\Models\Role;
use App\Models\User;
use App\Modules\TenantModules;
use App\Settings\CompanyBasics;
use App\Settings\Settings;
use App\Tenancy\TenantContext;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia;
use Modules\Crm\Domain\Companies;
use Modules\Crm\Domain\Company;
use Modules\Invoices\Contracts\DocumentBasis;
use Modules\Invoices\Domain\CatalogItem;
use Modules\Invoices\Domain\Invoice;
use Modules\Invoices\Domain\Invoices;
use Modules\Invoices\Domain\VatStatus;

/*
 * S-1787: the VAT status of the company counts from a day, and the day of the service decides, not the day
 * of the invoice. Country and currency are fixed once something was built on them.
 */

beforeEach(function () {
    $this->travelTo('2026-07-05 09:00:00');
    app(TenantModules::class)->enable('invoices');
    $this->admin = User::factory()->withTwoFactor()->create(['locale' => 'en']);
    app(RoleManager::class)->assign($this->admin, Role::query()->where('key', 'admin')->firstOrFail());
    $this->withSession(['auth.password_confirmed_at' => now()->getTimestamp()])->actingAs($this->admin);
});

/** A seller of the country with this VAT status from the beginning, and a client at home. */
function vatSeller(string $country, string $status): Company
{
    [$currency, $zone] = $country === 'DE' ? ['EUR', 'Europe/Berlin'] : ['BAM', 'Europe/Sarajevo'];
    app(TenantContext::class)->current()->update(['country_code' => $country, 'base_currency' => $currency, 'timezone' => $zone]);
    app(Settings::class)->save('invoices', ['legal_name' => 'Synthetic Seller', 'street' => 'Teststr. 1', 'postal_code' => '70000', 'city' => 'Ort', 'tax_number' => '4200000000000', 'vat_id' => $country === 'DE' ? 'DE999999999' : '200000000000', 'vat_status' => $status, 'legal_texts_confirmed' => true], test()->admin);
    app()->forgetScopedInstances();

    return app(Companies::class)->create([
        'company' => ['name' => 'Customer', 'kind' => 'customer', 'document_locale' => 'en', 'currency' => $currency, 'payment_days' => 14, 'einvoice_format' => 'pdf'],
        'tax' => ['tax_status' => 'domestic', 'country_code' => $country, 'vat_id' => null, 'tax_number' => '4200000000001'],
        'address' => ['line1' => 'Weg 2', 'city' => 'Ort', 'postal_code' => '71000', 'country_code' => $country],
    ], test()->admin);
}

/** A draft of 1,000.00 for a period of service. */
function vatDraft(Company $company, string $from, string $to): Invoice
{
    $draft = app(Invoices::class)->draft($company->id, $from, $to, [['description' => 'Work', 'quantity' => '1', 'unit' => 'piece', 'unit_price' => '1000', 'rate_class' => 'standard']], test()->admin);
    if (app(TenantContext::class)->current()->fresh()?->country_code === 'BA') {
        $draft->update(['fiscal_reference' => 'BF-1']);
    }

    return $draft;
}

/** Another status from a day on, as the page of the basics saves it. */
function vatChange(string $status, ?string $from): void
{
    app(CompanyBasics::class)->change(['vat_status' => $status, ...($from === null ? [] : ['vat_status_from' => $from])], test()->admin);
    app()->forgetScopedInstances();
}

/** @return array{int|null, list<string>} tax in minor units and the problems */
function vatOf(Invoice $draft): array
{
    $preview = app(Invoices::class)->preview($draft->refresh());

    return [$preview['totals']?->taxMinor, array_values(array_intersect($preview['problems'], ['vat_status_split', 'seller_status', 'tax_seller_status']))];
}

it('taxes a service by the status of its day', function (string $country, string $before, string $after, string $change, string $from, string $to, int $tax) {
    $company = vatSeller($country, $before);
    $draft = vatDraft($company, $from, $to);
    app(Invoices::class)->finalizeUnseen(vatDraft($company, '2026-01-01', '2026-01-31'), $this->admin);

    vatChange($after, $change);

    expect(vatOf($draft))->toBe([$tax, []]);
})->with([
    'DE small business to registered, service in June' => ['DE', 'small_business', 'registered', '2026-07-01', '2026-06-01', '2026-06-30', 0],
    'the same, service in July' => ['DE', 'small_business', 'registered', '2026-07-01', '2026-07-01', '2026-07-04', 19000],
    'BA not registered to registered, service in June' => ['BA', 'not_registered', 'registered', '2026-07-01', '2026-06-01', '2026-06-30', 0],
    'the same, service in July ' => ['BA', 'not_registered', 'registered', '2026-07-01', '2026-07-01', '2026-07-04', 17000],
    'DE registered to small business, service before' => ['DE', 'registered', 'small_business', '2026-07-01', '2026-06-01', '2026-06-30', 19000],
]);

it('asks to split a service period in which the status changes', function () {
    $company = vatSeller('DE', 'small_business');
    app(Invoices::class)->finalizeUnseen(vatDraft($company, '2026-01-01', '2026-01-31'), $this->admin);
    vatChange('registered', '2026-07-01');

    expect(vatOf(vatDraft($company, '2026-06-15', '2026-07-03'))[1])->toBe(['vat_status_split'])
        ->and(vatOf(vatDraft($company, '2026-07-01', '2026-07-03'))[1])->toBe([])
        ->and(vatOf(vatDraft($company, '2026-06-15', '2026-06-30'))[1])->toBe([]);
});

it('counts from the beginning while there is no document, and needs the day afterwards', function () {
    $company = vatSeller('DE', 'registered');
    vatChange('small_business', null);
    expect(app(VatStatus::class)->on('2020-01-01'))->toBe('small_business')->and(app(VatStatus::class)->latest())->toBeNull();

    app(Invoices::class)->finalizeUnseen(vatDraft($company, '2026-01-01', '2026-01-31'), $this->admin);
    $this->put('/setup/basics', ['vat_status' => 'registered'])->assertSessionHasErrors('vat_status_from');
    // The page of all settings has no field for the day, so it sends people to the basics.
    $this->put('/admin/settings/invoices', [...app(Settings::class)->values('invoices'), 'vat_status' => 'registered'])->assertSessionHasErrors('vat_status');
    expect(app(Settings::class)->get('invoices.vat_status'))->toBe('small_business');

    $this->put('/setup/basics', ['vat_status' => 'registered', 'vat_status_from' => '2026-08-01'])->assertSessionHasNoErrors()->assertRedirect();
    app()->forgetScopedInstances();
    // Until the day comes the old answer counts, also for quotes and other modules.
    expect(app(DocumentBasis::class)->seller()['vat_status'])->toBe('small_business')
        ->and(app(DocumentBasis::class)->seller('2026-08-01')['vat_status'])->toBe('registered');
    $this->get('/setup/basics')->assertInertia(fn (AssertableInertia $p) => $p->where('questions.0.note', fn (?string $note) => is_string($note) && str_contains($note, '2026')));
});

it('corrects or takes back the newest change on its own day, and refuses an earlier one', function () {
    vatSeller('DE', 'small_business');
    vatChange('registered', '2026-07-01');
    expect(fn () => vatChange('small_business', '2026-06-01'))->toThrow(ValidationException::class);
    app()->forgetScopedInstances();
    expect(app(VatStatus::class)->on('2026-06-30'))->toBe('small_business')->and(app(VatStatus::class)->on('2026-07-01'))->toBe('registered');

    vatChange('small_business', '2026-07-01');
    expect(app(VatStatus::class)->latest())->toBeNull()->and(app(VatStatus::class)->on('2026-07-01'))->toBe('small_business');
});

it('keeps two changes apart', function () {
    vatSeller('DE', 'small_business');
    vatChange('registered', '2025-01-01');
    vatChange('small_business', '2026-01-01');

    $status = app(VatStatus::class);
    expect([$status->on('2024-12-31'), $status->on('2025-06-01'), $status->on('2026-01-01')])->toBe(['small_business', 'registered', 'small_business'])
        ->and($status->changesWithin('2025-01-01', '2025-12-31'))->toBeFalse()
        ->and($status->changesWithin('2025-12-31', '2026-01-01'))->toBeTrue();
});

it('refuses a status the country does not have', function (string $country, string $status) {
    vatSeller($country, 'registered');

    $this->put('/setup/basics', ['vat_status' => $status])->assertSessionHasErrors('vat_status');
})->with([['DE', 'not_registered'], ['BA', 'small_business']]);

it('moves to another country only while nothing was issued, and starts over with what belongs to it', function () {
    $company = vatSeller('BA', 'registered');
    $draft = vatDraft($company, '2026-06-01', '2026-06-30');

    // A draft has an amount, so the currency stays; the country may still change.
    $this->put('/setup/basics', ['country' => 'US'])->assertSessionHasNoErrors();
    expect($this->tenant->fresh()?->country_code)->toBe('US')
        ->and(app(Settings::class)->get('invoices.legal_texts_confirmed'))->toBeFalse();
    $this->put('/setup/basics', ['currency' => 'EUR'])->assertSessionHasErrors('currency');

    $this->put('/setup/basics', ['country' => 'BA'])->assertSessionHasNoErrors();
    app(Settings::class)->save('invoices', ['legal_texts_confirmed' => true], $this->admin, only: true);
    app()->forgetScopedInstances();
    app(Invoices::class)->finalizeUnseen($draft->refresh(), $this->admin);
    $this->put('/setup/basics', ['country' => 'DE'])->assertSessionHasErrors('country');
});

it('refuses a country that does not know a tax class in use, and a status it does not have', function () {
    vatSeller('BA', 'registered');
    $this->tenant->update(['country_code' => 'US', 'base_currency' => 'USD']);
    CatalogItem::query()->create(['name' => 'Exempt course', 'description' => '', 'unit' => 'piece', 'unit_price' => '10', 'currency' => 'USD', 'locale' => 'en', 'rate_class' => 'exempt', 'created_by' => $this->admin->id]);

    $this->put('/setup/basics', ['country' => 'DE'])->assertSessionHasErrors(['country' => __('invoices:errors.country_classes', ['names' => 'Exempt course'])]);
    CatalogItem::query()->update(['rate_class' => 'standard']);
    // The item keeps its own currency, so the one of the company may change.
    $this->put('/setup/basics', ['country' => 'DE', 'currency' => 'EUR', 'vat_status' => 'not_registered'])->assertSessionHasErrors('vat_status');
    $this->put('/setup/basics', ['country' => 'DE', 'currency' => 'EUR'])->assertSessionHasNoErrors();
    expect($this->tenant->fresh()?->base_currency)->toBe('EUR')->and(CatalogItem::query()->sole()->currency)->toBe('USD');
});
