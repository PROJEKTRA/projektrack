<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Authorization\RoleManager;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Modules\TenantModules;
use App\Settings\Settings;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Modules\Crm\Domain\Companies;
use Modules\Crm\Domain\Company;
use Modules\Invoices\Domain\Invoice;
use Modules\Invoices\Domain\Invoices;
use Modules\Invoices\Domain\RecurringInvoice;

/*
 * PRD-INV-01: recurring invoices.
 */

beforeEach(function () {
    $this->travelTo('2027-01-15 08:00:00');
    $this->tenant->update(['country_code' => 'DE', 'base_currency' => 'EUR', 'timezone' => 'Europe/Berlin']);
    app(TenantModules::class)->enable('invoices');
    app()->forgetScopedInstances();
    $this->controller = recUser('controller');
    $this->company = app(Companies::class)->create([
        'company' => ['name' => 'Customer One', 'kind' => 'customer', 'document_locale' => 'en', 'currency' => 'EUR', 'payment_days' => 14, 'einvoice_format' => 'pdf'],
        'tax' => ['tax_status' => 'domestic', 'country_code' => 'DE', 'vat_id' => null],
        'address' => ['line1' => 'Weg 2', 'city' => 'Ort', 'postal_code' => '10000', 'country_code' => 'DE'],
    ], $this->controller);
});

function recUser(string $role): User
{
    $user = User::factory()->withTwoFactor()->create(['locale' => 'en']);
    app(RoleManager::class)->assign($user, Role::query()->where('key', $role)->firstOrFail());
    app()->forgetScopedInstances();

    return $user;
}

/** @return array<string, mixed> */
function recData(array $overrides = []): array
{
    return [
        'company_id' => test()->company->id, 'title' => 'Maintenance', 'starts_on' => '2027-01-01', 'months' => 1, 'ends_on' => null, 'in_advance' => true,
        'lines' => [['description' => 'Maintenance', 'quantity' => '1', 'unit' => 'flat', 'unit_price' => '250,00', 'rate_class' => 'standard']], ...$overrides,
    ];
}

function recSave(array $overrides = []): TestResponse
{
    return test()->actingAs(test()->controller)->post('/invoices/recurring', recData($overrides));
}

/** @return list<string> the periods that have a draft */
function recRun(): array
{
    Artisan::call('projektrack:invoices:recurring');
    app(TenantContext::class)->set(Tenant::query()->findOrFail(test()->controller->tenant_id));

    return Invoice::query()->orderBy('service_from')->get()->map(fn (Invoice $i): string => $i->service_from->toDateString().' '.$i->service_to->toDateString())->all();
}

it('makes one draft per period, however often it runs', function () {
    recSave()->assertSessionHasNoErrors();
    expect(recRun())->toBe(['2027-01-01 2027-01-31'])->and(recRun())->toHaveCount(1);
    $draft = Invoice::query()->sole();
    expect($draft->only(['status', 'net_minor', 'currency', 'company_id']))->toBe(['status' => 'draft', 'net_minor' => 25_000, 'currency' => 'EUR', 'company_id' => $this->company->id])
        ->and(DB::table('notifications')->where('user_id', $this->controller->id)->count())->toBe(1);
    $this->travelTo('2027-02-01 08:00:00');
    expect(recRun())->toBe(['2027-01-01 2027-01-31', '2027-02-01 2027-02-28']);
});

it('bills after the period on the day after its last', function () {
    recSave(['in_advance' => false])->assertSessionHasNoErrors();
    expect(recRun())->toBe([]);
    $this->travelTo('2027-01-31 22:30:00');
    expect(recRun())->toBe([]);
    // Midnight in Berlin, still January in UTC.
    $this->travelTo('2027-01-31 23:30:00');
    expect(recRun())->toBe(['2027-01-01 2027-01-31']);
});

it('comes back to the 31st after short months and through a leap year', function () {
    recSave(['starts_on' => '2027-12-31'])->assertSessionHasNoErrors();
    $this->travelTo('2028-04-30 08:00:00');
    expect(recRun())->toBe(['2027-12-31 2028-01-30', '2028-01-31 2028-02-28', '2028-02-29 2028-03-30', '2028-03-31 2028-04-29', '2028-04-30 2028-05-30']);
});

it('stops with the last period and bills no half one', function () {
    recSave(['months' => 3, 'ends_on' => '2027-05-31'])->assertSessionHasErrors('ends_on');
    recSave(['months' => 3, 'ends_on' => '2027-06-30'])->assertSessionHasNoErrors();
    $this->travelTo('2029-01-01 08:00:00');
    expect(recRun())->toBe(['2027-01-01 2027-03-31', '2027-04-01 2027-06-30']);
    expect(RecurringInvoice::query()->sole()->nextOn())->toBeNull();
});

it('keeps first day and rhythm once a period is billed, and takes new prices from then on', function () {
    recSave()->assertSessionHasNoErrors();
    recRun();
    $plan = RecurringInvoice::query()->sole();
    $this->put("/invoices/recurring/{$plan->id}", recData(['months' => 3]))->assertSessionHasErrors('starts_on');
    $dearer = [['description' => 'Maintenance', 'quantity' => '1', 'unit' => 'flat', 'unit_price' => '300', 'rate_class' => 'standard']];
    $this->put("/invoices/recurring/{$plan->id}", recData(['lines' => $dearer]))->assertSessionHasNoErrors();
    $this->travelTo('2027-02-01 08:00:00');
    recRun();
    expect(Invoice::query()->orderBy('service_from')->pluck('net_minor')->all())->toBe([25_000, 30_000]);
});

it('says why there is no draft, and makes it once that is solved', function () {
    recSave()->assertSessionHasNoErrors();
    Company::query()->whereKey($this->company->id)->update(['currency' => 'USD']);
    expect(recRun())->toBe([])->and(RecurringInvoice::query()->sole()->problem)->toContain('EUR');
    Company::query()->whereKey($this->company->id)->update(['currency' => 'EUR']);
    expect(recRun())->toHaveCount(1)->and(RecurringInvoice::query()->sole()->problem)->toBeNull();
});

it('refuses plans no invoice can come from', function () {
    recSave(['lines' => []])->assertSessionHasErrors('lines');
    recSave(['months' => 2])->assertSessionHasErrors('months');
    $huge = ['description' => 'x', 'quantity' => '9999999999', 'unit' => 'piece', 'unit_price' => '9999999999', 'rate_class' => 'standard'];
    recSave(['lines' => [$huge, $huge]])->assertSessionHasErrors('lines');
    expect(RecurringInvoice::query()->count())->toBe(0);
});

it('keeps plans with those who may and inside the company', function () {
    recSave()->assertSessionHasNoErrors();
    $plan = RecurringInvoice::query()->sole();
    $this->get('/invoices/recurring')->assertOk();
    $this->actingAs(recUser('employee'))->get('/invoices/recurring')->assertForbidden();
    $this->delete("/invoices/recurring/{$plan->id}")->assertForbidden();
    app(TenantContext::class)->run(Tenant::factory()->create(), fn () => expect(RecurringInvoice::query()->find($plan->id))->toBeNull());
    app(TenantContext::class)->set($this->tenant);
    $this->actingAs($this->controller)->delete("/invoices/recurring/{$plan->id}")->assertSessionHasNoErrors();
    expect(RecurringInvoice::query()->count())->toBe(0);
});

it('lets a draft in advance be issued while its period runs, and warns of it', function () {
    app(Settings::class)->save('invoices', ['legal_name' => 'Synthetic Seller GmbH', 'street' => 'Teststr. 1', 'postal_code' => '70173', 'city' => 'Stuttgart', 'tax_number' => '99/999/99999', 'vat_id' => 'DE999999999', 'vat_status' => 'registered', 'bank' => 'Test Bank', 'iban' => 'DE89 3704 0044 0532 0130 00', 'bic' => 'TESTDEXX', 'contact' => 'billing@example.test', 'contact_name' => 'Test Contact', 'contact_phone' => '+49 000 0000', 'contact_email' => 'billing@example.test', 'legal_texts_confirmed' => true], recUser('admin'));
    app()->forgetScopedInstances();
    recSave(['months' => 12])->assertSessionHasNoErrors();
    recRun();
    $draft = Invoice::query()->sole();
    expect(app(Invoices::class)->preview($draft))->toMatchArray(['problems' => [], 'warnings' => ['billed_in_advance']]);
    $issued = app(Invoices::class)->finalizeUnseen($draft, $this->controller);
    expect($issued->service_to->toDateString())->toBe('2027-12-31')->and($issued->status)->toBe('finalized');
    // Its correction too.
    expect(app(Invoices::class)->preview(app(Invoices::class)->correct($issued, $this->controller))['problems'])->toBe([]);
    // One made by hand still waits for the end of its period.
    $byHand = app(Invoices::class)->draft($this->company->id, '2027-01-01', '2027-12-31', [['description' => 'Work', 'quantity' => '1', 'unit' => 'piece', 'unit_price' => '10', 'rate_class' => 'standard']], $this->controller);
    expect(app(Invoices::class)->preview($byHand)['problems'])->toBe(['future_service']);
});

it('tells somebody who can act when a draft is made or cannot be made, once', function () {
    recSave()->assertSessionHasNoErrors();
    $other = recUser('controller');
    $this->controller->forceFill(['deactivated_at' => now()])->save();
    Company::query()->whereKey($this->company->id)->update(['currency' => 'USD']);
    recRun();
    recRun();
    expect(DB::table('notifications')->where('user_id', $this->controller->id)->count())->toBe(0)->and(DB::table('notifications')->where('user_id', $other->id)->count())->toBe(1);
    Company::query()->whereKey($this->company->id)->update(['currency' => 'EUR']);
    recRun();
    expect(DB::table('notifications')->where('user_id', $other->id)->count())->toBe(2);
});

it('keeps the reason in the language of the company and marks its drafts', function () {
    $this->tenant->update(['default_locale' => 'bs']);
    recSave()->assertSessionHasNoErrors();
    Company::query()->whereKey($this->company->id)->update(['currency' => 'USD']);
    recRun();
    expect(RecurringInvoice::query()->sole()->problem)->toContain('valut')->and(app()->getLocale())->not->toBe('bs');
    Company::query()->whereKey($this->company->id)->update(['currency' => 'EUR']);
    recRun();
    $this->actingAs($this->controller)->get('/invoices/'.Invoice::query()->sole()->id)->assertInertia(fn ($page) => $page->where('invoice.recurring', true));
});
