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
function vatChange(string $status, ?string $from, bool $confirmed = false): void
{
    app(CompanyBasics::class)->change(['vat_status' => $status, 'vat_status_confirmed' => $confirmed, ...($from === null ? [] : ['vat_status_from' => $from])], test()->admin);
    app()->forgetScopedInstances();
}

/** @return array{int|null, list<string>} tax in minor units and the problems */
function vatOf(Invoice $draft): array
{
    $preview = app(Invoices::class)->preview($draft->refresh());

    return [$preview['totals']?->taxMinor, array_values(array_intersect($preview['problems'], ['vat_status_split', 'vat_status_early', 'seller_status', 'tax_seller_status']))];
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

it('names issued invoices of the time from the day on before it saves another status, and they can be corrected', function () {
    $company = vatSeller('DE', 'small_business');
    $june = app(Invoices::class)->finalizeUnseen(vatDraft($company, '2026-06-01', '2026-06-30'), $this->admin);
    $july = app(Invoices::class)->finalizeUnseen(vatDraft($company, '2026-07-01', '2026-07-04'), $this->admin);
    expect($july->tax_minor)->toBe(0);

    $answer = ['vat_status' => 'registered', 'vat_status_from' => '2026-07-01'];
    $this->put('/setup/basics', $answer)->assertSessionHasErrors('vat_status_confirm');
    expect(session('errors')->first('vat_status_confirm'))->toContain((string) $july->number)->not->toContain((string) $june->number)
        ->and(app(Settings::class)->get('invoices.vat_status'))->toBe('small_business');

    $this->put('/setup/basics', [...$answer, 'vat_status_confirmed' => true])->assertSessionHasNoErrors()->assertRedirect();
    app()->forgetScopedInstances();
    expect($july->refresh()->only(['net_minor', 'tax_minor']))->toBe(['net_minor' => 100000, 'tax_minor' => 0]);
    $draft = app(Invoices::class)->correct($july, $this->admin);
    expect(vatOf($draft))->toBe([19000, []])
        // The cancellation of the old one keeps its tax.
        ->and(Invoice::query()->where('cancels_id', $july->id)->sole()->only(['net_minor', 'tax_minor']))->toBe(['net_minor' => -100000, 'tax_minor' => 0]);
});

it('cancels and credits an invoice with the tax it was issued with', function () {
    $company = vatSeller('DE', 'registered');
    $june = app(Invoices::class)->finalizeUnseen(vatDraft($company, '2026-06-01', '2026-06-30'), $this->admin);
    vatChange('small_business', '2026-07-01');

    app(Invoices::class)->cancel($june, $this->admin);
    expect(Invoice::query()->where('cancels_id', $june->id)->sole()->only(['net_minor', 'tax_minor', 'gross_minor']))->toBe(['net_minor' => -100000, 'tax_minor' => -19000, 'gross_minor' => -119000]);

    $july = app(Invoices::class)->finalizeUnseen(vatDraft($company, '2026-06-01', '2026-06-30'), $this->admin);
    $note = app(Invoices::class)->credit($july->refresh(), [1 => 50000], 'Half of the work was not done.', $this->admin);
    expect($note->refresh()->only(['kind', 'net_minor', 'tax_minor', 'gross_minor']))->toBe(['kind' => 'credit_note', 'net_minor' => -50000, 'tax_minor' => -9500, 'gross_minor' => -59500]);
});

it('does not issue an invoice in advance with the tax of a status that does not count yet', function (string $before, string $after) {
    $this->travelTo('2026-06-20 09:00:00');
    $company = vatSeller('BA', $before);
    app(Invoices::class)->finalizeUnseen(vatDraft($company, '2026-01-01', '2026-01-31'), $this->admin);
    vatChange($after, '2026-07-01');
    $draft = vatDraft($company, '2026-08-01', '2026-08-31');
    $draft->update(['billed_in_advance' => true]);

    expect(vatOf($draft)[1])->toBe(['vat_status_early'])
        ->and(fn () => app(Invoices::class)->finalizeUnseen($draft->refresh(), $this->admin))->toThrow(ValidationException::class);
    $this->travelTo('2026-07-01 09:00:00');
    app()->forgetScopedInstances();
    expect(vatOf($draft))->toBe([$after === 'registered' ? 17000 : 0, []]);
})->with([['not_registered', 'registered'], ['registered', 'not_registered']]);

it('counts the borders of a day right', function () {
    $company = vatSeller('DE', 'small_business');
    vatChange('registered', '2026-07-01');

    expect(vatOf(vatDraft($company, '2026-06-30', '2026-06-30')))->toBe([0, []])->and(vatOf(vatDraft($company, '2026-07-01', '2026-07-01')))->toBe([19000, []]);
    // Half past midnight of the first day in the time zone of the company.
    $this->travelTo('2026-06-30 22:30:00');
    app()->forgetScopedInstances();
    expect(app(VatStatus::class)->on())->toBe('registered');
});

it('refuses a day more than a year ahead, and another day for the status that counts already', function () {
    vatSeller('DE', 'small_business');
    $this->put('/setup/basics', ['vat_status' => 'registered', 'vat_status_from' => '2062-07-01'])->assertSessionHasErrors('vat_status_from');
    $this->put('/setup/basics', ['vat_status' => 'registered', 'vat_status_from' => '2026-07-01'])->assertSessionHasNoErrors();
    app()->forgetScopedInstances();
    $this->put('/setup/basics', ['vat_status' => 'registered', 'vat_status_from' => '2026-08-01'])->assertSessionHasErrors('vat_status_from');
    expect(app(VatStatus::class)->latest()['from'] ?? null)->toBe('2026-07-01');
});

it('says that a day does not fit a status that counts from the beginning', function () {
    vatSeller('DE', 'small_business');
    $this->put('/setup/basics', ['vat_status' => 'small_business', 'vat_status_from' => '2026-07-01'])->assertSessionHasErrors(['vat_status_from' => __('invoices:errors.vat_status_beginning')]);
});

it('does not say that a company in the VAT system is not in it', function () {
    $company = vatSeller('BA', 'not_registered');
    $june = vatDraft($company, '2026-06-01', '2026-06-30');
    $notices = fn (): array => app(Invoices::class)->preview($june->refresh())['notices'];
    expect($notices())->toBe(['invoices:legal_notice.ba_not_registered']);
    app(Invoices::class)->finalizeUnseen(vatDraft($company, '2026-01-01', '2026-01-31'), $this->admin);
    vatChange('registered', '2026-07-01');

    expect($notices())->toBe(['invoices:legal_notice.ba_not_registered_then']);
});

it('shows no tax while typing where the status changes within the period, and says why', function () {
    $company = vatSeller('DE', 'small_business');
    app(Invoices::class)->finalizeUnseen(vatDraft($company, '2026-01-01', '2026-01-31'), $this->admin);
    vatChange('registered', '2026-07-01');
    $draft = vatDraft($company, '2026-06-15', '2026-07-03');
    $line = ['description' => 'Work', 'quantity' => '1', 'unit' => 'piece', 'unit_price' => '1000', 'rate_class' => 'standard'];

    $this->postJson("/invoices/{$draft->id}/draft-totals", ['service_from' => '2026-06-15', 'service_to' => '2026-07-03', 'lines' => [$line]])->assertOk()
        ->assertJsonPath('net_minor', 100000)->assertJsonPath('tax_minor', null)->assertJsonPath('gross_minor', null)->assertJsonPath('undecided', [__('invoices:problem.vat_status_split')]);
});

it('forgets the statuses of the old country with a move', function () {
    $company = vatSeller('DE', 'small_business');
    vatChange('registered', '2026-07-01');
    $this->put('/setup/basics', ['country' => 'BA', 'vat_status' => 'registered'])->assertSessionHasNoErrors()->assertRedirect();
    app()->forgetScopedInstances();
    expect(app(VatStatus::class)->latest())->toBeNull()->and(app(VatStatus::class)->on('2026-06-30'))->toBe('registered');

    // Country, status and day in one step: the status before does not exist there.
    $this->put('/setup/basics', ['country' => 'DE', 'vat_status' => 'small_business'])->assertSessionHasNoErrors();
    app()->forgetScopedInstances();
    $this->put('/setup/basics', ['country' => 'BA', 'vat_status' => 'registered', 'vat_status_from' => '2026-07-01'])->assertSessionHasNoErrors();
    app()->forgetScopedInstances();
    expect(app(VatStatus::class)->latest())->toBeNull();
});
