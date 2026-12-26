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
use App\Settings\Settings;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia;
use Modules\Crm\Contracts\CompanyDirectory;
use Modules\Crm\Domain\Companies;
use Modules\Crm\Domain\Company;
use Modules\Invoices\Domain\Invoice;
use Modules\Invoices\Domain\InvoiceDelivery;
use Modules\Invoices\Domain\Invoices;
use Modules\Invoices\Domain\SendInvoice;

// S-1803: how invoices reach a client, and what a person did for it.

beforeEach(function () {
    foreach (['crm', 'invoices'] as $module) {
        app(TenantModules::class)->enable($module);
    }
    $this->travelTo('2027-01-12 10:00:00');
    $this->tenant->update(['country_code' => 'DE', 'base_currency' => 'EUR', 'timezone' => 'Europe/Berlin']);
    app(Settings::class)->save('invoices', ['legal_name' => 'Synthetic Seller GmbH', 'street' => 'Teststr. 1', 'postal_code' => '70173', 'city' => 'Stuttgart', 'tax_number' => '99/999/99999', 'vat_id' => 'DE999999999', 'vat_status' => 'registered', 'bank' => 'Test Bank', 'iban' => 'DE89 3704 0044 0532 0130 00', 'bic' => 'TESTDEXX', 'contact' => 'billing@example.test', 'contact_name' => 'Test Contact', 'contact_phone' => '+49 000 0000', 'contact_email' => 'billing@example.test', 'legal_texts_confirmed' => true], hoUser('admin'));
    app()->forgetScopedInstances();
});

function hoUser(string $role): User
{
    $user = User::factory()->withTwoFactor()->create(['locale' => 'en']);
    app(RoleManager::class)->assign($user, Role::query()->where('key', $role)->firstOrFail());

    return $user;
}

function hoCompany(array $changes = []): Company
{
    return app(Companies::class)->create(['company' => ['name' => 'Portal Client', 'kind' => 'customer', 'document_locale' => 'en', 'currency' => 'EUR', 'payment_days' => 14, 'einvoice_format' => 'pdf', ...$changes], 'tax' => ['tax_status' => 'domestic', 'country_code' => 'DE', 'vat_id' => null, 'tax_number' => null], 'address' => ['line1' => 'Street 1', 'postal_code' => '1000', 'city' => 'Town', 'country_code' => 'DE']], hoUser('admin'));
}

/** Issued on 10 January, two days ago. */
function hoInvoice(Company $company, bool $issued = true, string $price = '1000'): Invoice
{
    $user = hoUser('controller');
    $draft = app(Invoices::class)->draft($company->id, '2027-01-01', '2027-01-05', [['description' => 'Work', 'quantity' => '1', 'unit' => 'piece', 'unit_price' => $price, 'rate_class' => 'standard']], $user);
    if (! $issued) {
        return $draft;
    }
    test()->travelTo('2027-01-10 10:00:00');
    $invoice = app(Invoices::class)->finalizeUnseen($draft, $user);
    test()->travelTo('2027-01-12 10:00:00');

    return $invoice;
}

it('goes on with mail for every client until something else is chosen', function () {
    $company = hoCompany();
    expect($company->delivery_channel)->toBe('email')->and(app(CompanyDirectory::class)->invoiceChannel($company->id))->toBe('email');
    $this->actingAs(hoUser('admin'));
    $input = ['name' => 'Portal Client', 'kind' => 'customer', 'document_locale' => 'en', 'currency' => 'EUR', 'payment_days' => 14, 'einvoice_format' => 'pdf'];
    $this->put("/crm/companies/{$company->id}", [...$input, 'delivery_channel' => 'pigeon'])->assertSessionHasErrors('delivery_channel');
    $this->put("/crm/companies/{$company->id}", [...$input, 'delivery_channel' => 'portal'])->assertSessionHasNoErrors()->assertRedirect();
    // An app that knows nothing of it changes nothing of it.
    $this->put("/crm/companies/{$company->id}", $input)->assertSessionHasNoErrors()->assertRedirect();
    expect(app(CompanyDirectory::class)->invoiceChannel($company->id))->toBe('portal');
});

it('notes the handover with day, person and reference, and sends nothing', function () {
    Queue::fake([SendInvoice::class]);
    $invoice = hoInvoice(hoCompany(['delivery_channel' => 'portal']));
    $this->actingAs($user = hoUser('controller'));
    $this->get("/invoices/{$invoice->id}")->assertInertia(fn (AssertableInertia $p) => $p->where('channel', 'portal')->has('deliveries', 0));
    $this->post("/invoices/{$invoice->id}/handover", ['channel' => 'portal', 'delivered_on' => '2027-01-11', 'reference' => 'REC-77'])->assertSessionHasNoErrors()->assertRedirect();

    $delivery = InvoiceDelivery::query()->sole();
    expect($delivery->only(['kind', 'status', 'reference', 'sent_by', 'recipient']))->toBe(['kind' => 'portal', 'status' => 'delivered', 'reference' => 'REC-77', 'sent_by' => $user->id, 'recipient' => ''])
        ->and($delivery->delivered_on?->toDateString())->toBe('2027-01-11')
        ->and(AuditEntry::query()->where('action', 'invoices.handed_over')->sole()->contextData())->toEqual(['number' => $invoice->number, 'channel' => 'portal', 'delivered_on' => '2027-01-11', 'reference' => 'REC-77']);
    $this->get("/invoices/{$invoice->id}")->assertInertia(fn (AssertableInertia $p) => $p->where('deliveries.0.on', '2027-01-11')->where('deliveries.0.reference', 'REC-77'));
    // It is no mail that could be sent again.
    $this->post("/invoices/{$invoice->id}/deliveries/{$delivery->id}/retry")->assertStatus(422);
    Queue::assertNothingPushed();
});

it('refuses a day that cannot be, a draft, another way and whoever may not issue', function () {
    $company = hoCompany(['delivery_channel' => 'paper']);
    $invoice = hoInvoice($company);
    $this->actingAs(hoUser('controller'));
    foreach (['2027-01-09', '2027-01-13', '12.01.2027', ''] as $day) {
        $this->post("/invoices/{$invoice->id}/handover", ['channel' => 'paper', 'delivered_on' => $day])->assertSessionHasErrors('delivered_on');
    }
    $this->post("/invoices/{$invoice->id}/handover", ['channel' => 'email', 'delivered_on' => '2027-01-11'])->assertSessionHasErrors('channel');
    $this->post("/invoices/{$invoice->id}/handover", ['channel' => 'paper', 'delivered_on' => '2027-01-11', 'reference' => str_repeat('x', 121)])->assertSessionHasErrors('reference');
    $draft = hoInvoice($company, false);
    $this->post("/invoices/{$draft->id}/handover", ['channel' => 'paper', 'delivered_on' => '2027-01-11'])->assertStatus(422);
    $this->actingAs(hoUser('employee'))->post("/invoices/{$invoice->id}/handover", ['channel' => 'paper', 'delivered_on' => '2027-01-11'])->assertForbidden();
    expect(InvoiceDelivery::query()->count())->toBe(0);
});

it('does the same for an app', function () {
    $invoice = hoInvoice(hoCompany(['delivery_channel' => 'portal']));
    $user = hoUser('controller');
    app(RoleManager::class)->grant(Role::query()->where('key', 'controller')->firstOrFail(), ['core.api_tokens.manage'], hoUser('admin'));
    $secret = app(ApiTokens::class)->create($user->fresh(), 'Books', ['invoices:issue'], 30)['secret'];
    app('auth')->forgetGuards();
    $this->withToken($secret)->postJson("/api/v1/invoices/{$invoice->id}/handover", ['channel' => 'portal', 'delivered_on' => '2027-01-12'])->assertCreated()->assertExactJson(['delivered_on' => '2027-01-12']);
    $this->withToken($secret)->postJson("/api/v1/invoices/{$invoice->id}/handover", ['channel' => 'portal', 'delivered_on' => '2027-02-01'])->assertUnprocessable();
    expect(InvoiceDelivery::query()->sole()->sent_by)->toBe($user->id);
});

it('warns, and never stops, when a German business client would get no e-invoice (G1)', function (array $company, array $tax, string $seller, bool $warned) {
    $client = hoCompany($company);
    app(Companies::class)->update($client, ['company' => [], 'tax' => ['tax_status' => 'domestic', 'country_code' => 'DE', 'vat_id' => null, 'tax_number' => null, ...$tax]], hoUser('admin'));
    $this->tenant->update(['country_code' => $seller]);
    app()->forgetScopedInstances();
    app(TenantContext::class)->set($this->tenant->fresh());
    $draft = hoInvoice($client, false);
    $preview = app(Invoices::class)->preview($draft);
    expect(in_array('einvoice_de', $preview['warnings'], true))->toBe($warned)->and($preview['problems'])->not->toContain('einvoice_de');
})->with([
    'structured, but on paper' => [['delivery_channel' => 'paper', 'einvoice_format' => 'zugferd'], [], 'DE', true],
    'a plain PDF by mail' => [[], [], 'DE', true],
    'structured by mail' => [['einvoice_format' => 'zugferd'], [], 'DE', false],
    'structured in the portal' => [['delivery_channel' => 'portal', 'einvoice_format' => 'zugferd'], [], 'DE', false],
    'a private person' => [['delivery_channel' => 'paper'], ['tax_status' => 'private'], 'DE', false],
    'a seller elsewhere' => [['delivery_channel' => 'paper'], ['tax_status' => 'third_country'], 'BA', false],
]);

it('says nothing of an e-invoice for a small amount or from a small business (L1)', function (string $price, string $status, bool $warned) {
    if ($status !== 'registered') {
        app(Settings::class)->save('invoices', ['vat_status' => $status, 'vat_id' => null], hoUser('admin'), only: true);
        app()->forgetScopedInstances();
    }
    $preview = app(Invoices::class)->preview(hoInvoice(hoCompany(), false, $price));
    expect(in_array('einvoice_de', $preview['warnings'], true))->toBe($warned);
})->with([
    '250.00 EUR with tax' => ['210.08', 'registered', false],
    '250.01 EUR with tax' => ['210.09', 'registered', true],
    'a small business' => ['1000', 'small_business', false],
]);

it('keeps the handover on the page beside many mails, with who noted it (G3)', function () {
    $invoice = hoInvoice(hoCompany(['delivery_channel' => 'portal']));
    $this->actingAs($user = hoUser('controller'));
    $this->post("/invoices/{$invoice->id}/handover", ['channel' => 'portal', 'delivered_on' => '2027-01-11'])->assertSessionHasNoErrors();
    $this->travel(5)->minutes();
    foreach (range(1, 20) as $n) {
        InvoiceDelivery::query()->create(['invoice_id' => $invoice->id, 'recipient' => "p{$n}@example.test", 'kind' => 'to', 'status' => 'sent', 'sent_by' => $user->id]);
    }
    $this->get("/invoices/{$invoice->id}")->assertInertia(fn (AssertableInertia $p) => $p->where('deliveries', fn ($all): bool => collect($all)->where('kind', 'portal')->pluck('by')->all() === [$user->name]));
});

it('lets only somebody who may change the tax data choose the way, and writes both down (G5)', function () {
    $company = hoCompany();
    $role = Role::query()->create(['key' => 'own_editor', 'name_string' => 'Editor'])->refresh();
    app(RoleManager::class)->grant($role, ['crm.view', 'crm.manage'], hoUser('admin'));
    $editor = User::factory()->create();
    app(RoleManager::class)->assign($editor, $role);
    $input = ['name' => 'Other Name', 'kind' => 'customer', 'document_locale' => 'en', 'currency' => 'EUR', 'payment_days' => 14, 'einvoice_format' => 'pdf'];
    $this->actingAs($editor->fresh())->put("/crm/companies/{$company->id}", [...$input, 'delivery_channel' => 'paper'])->assertForbidden();
    // The form sends what is there already.
    $this->put("/crm/companies/{$company->id}", [...$input, 'delivery_channel' => 'email'])->assertSessionHasNoErrors()->assertRedirect();
    expect($company->fresh()->only(['name', 'delivery_channel']))->toBe(['name' => 'Other Name', 'delivery_channel' => 'email']);
    $this->actingAs(hoUser('admin'))->put("/crm/companies/{$company->id}", [...$input, 'delivery_channel' => 'paper'])->assertSessionHasNoErrors()->assertRedirect();
    expect(AuditEntry::query()->where('action', 'crm.company.updated')->latest('seq')->first()->contextData()['delivery_channel'])->toEqual(['from' => 'email', 'to' => 'paper']);
});

it('asks no sharing rule for a handover that cannot be sent again (G7)', function () {
    $invoice = hoInvoice(hoCompany(['delivery_channel' => 'portal']));
    $this->actingAs(hoUser('controller'))->post("/invoices/{$invoice->id}/handover", ['channel' => 'portal', 'delivered_on' => '2027-01-11'])->assertSessionHasNoErrors();
    $settings = app(Settings::class);
    $settings->save('core', [...$settings->values('core'), 'external_share_domains' => 'customer.test'], hoUser('admin'));
    app()->forgetScopedInstances();
    $before = AuditEntry::query()->count();
    $this->post("/invoices/{$invoice->id}/deliveries/".InvoiceDelivery::query()->sole()->id.'/retry')->assertStatus(422);
    expect(AuditEntry::query()->count())->toBe($before);
});

it('refuses a year that nobody can mean (F4)', function () {
    $invoice = hoInvoice(hoCompany());
    $this->actingAs(hoUser('controller'));
    foreach (['1405-11-16', '2648-04-26'] as $day) {
        $this->post("/invoices/{$invoice->id}/payments", ['amount' => '10', 'paid_on' => $day])->assertSessionHasErrors('paid_on');
    }
});

it('makes no file of a period with an empty day (F3)', function () {
    $this->actingAs(hoUser('controller'));
    $this->get('/invoices/accounting/export?format=csv&from=&to=2027-01-31')->assertSessionHasErrors('from');
    $this->get('/invoices/accounting/export?format=csv&from=2027-01-01&to=')->assertSessionHasErrors('to');
    // Not named at all: the fiscal year to date, as before.
    $this->get('/invoices/accounting/export?format=csv')->assertOk();
});
