<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Audit\CanonicalJson;
use App\Authorization\RoleManager;
use App\Documents\NumberSequence;
use App\Documents\Pdf;
use App\Domain\Tax\TaxCase;
use App\Domain\Tax\TaxContext;
use App\Domain\Tax\TaxEngine;
use App\Domain\Tax\TaxReviewRequired;
use App\Models\AuditEntry;
use App\Models\ProjectRole;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Modules\TenantModules;
use App\Settings\Settings;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\View;
use Illuminate\Validation\ValidationException;
use Modules\Crm\Domain\Address;
use Modules\Crm\Domain\Companies;
use Modules\Crm\Domain\Company;
use Modules\Crm\Domain\Contact;
use Modules\Invoices\Domain\EInvoice;
use Modules\Invoices\Domain\Invoice;
use Modules\Invoices\Domain\InvoiceDoc;
use Modules\Invoices\Domain\InvoicePdf;
use Modules\Invoices\Domain\Invoices;
use Modules\Projects\Domain\Project;
use Modules\Projects\Domain\ProjectMember;
use Modules\Projects\Domain\WorkBreakdown;
use Modules\Rates\Domain\ExchangeRate;
use Modules\Rates\Domain\RateRule;
use Modules\Rates\Domain\Rates;
use Modules\Timesheets\Domain\TimeEntry;
use Modules\Timesheets\Domain\Timesheets;

/*
 * Acceptance criteria of S-0937, S-0960 to S-0964, S-0970 and S-0972 that had
 * no test of their own (QA report 0.9, section 5). Helpers carry their own
 * names, so this file runs next to InvoiceTest.php in one process.
 */

beforeEach(function () {
    $this->travelTo('2026-11-05 09:00:00');
    $this->tenant->update(['country_code' => 'DE', 'base_currency' => 'EUR', 'timezone' => 'Europe/Berlin']);
    app(TenantModules::class)->enable('service_reports');
    app(TenantModules::class)->enable('invoices');
    $this->controller = storyUser('controller');
    $this->withSession(['auth.password_confirmed_at' => time()]);
    storySeller();
    $this->company = storyCompany('domestic', 'DE', null);
});

function storyUser(string $role): User
{
    $user = User::factory()->withTwoFactor()->create(['locale' => 'en']);
    app(RoleManager::class)->assign($user, Role::query()->where('key', $role)->firstOrFail());

    return $user;
}

/** @param array<string, mixed> $changes */
function storySeller(array $changes = []): void
{
    app(Settings::class)->save('invoices', array_replace(['legal_name' => 'Synthetic Seller GmbH', 'street' => 'Teststr. 1', 'postal_code' => '70173', 'city' => 'Stuttgart', 'tax_number' => '99/999/99999', 'vat_id' => 'DE999999999', 'vat_status' => 'registered', 'bank' => 'Test Bank', 'iban' => 'DE89 3704 0044 0532 0130 00', 'bic' => 'TESTDEXX', 'contact' => 'billing@example.test', 'contact_name' => 'Test Contact', 'contact_phone' => '+49 000 0000', 'contact_email' => 'billing@example.test', 'legal_texts_confirmed' => true], $changes), storyUser('admin'));
    app()->forgetScopedInstances();
}

/** @param array<string, mixed> $company */
function storyCompany(string $status, string $country, ?string $vatId, array $company = [], ?string $postalCode = '1000'): Company
{
    return app(Companies::class)->create([
        'company' => array_replace(['name' => "Customer {$country}", 'kind' => 'customer', 'document_locale' => 'en', 'currency' => 'EUR', 'payment_days' => 14, 'einvoice_format' => 'pdf'], $company),
        'tax' => ['tax_status' => $status, 'country_code' => $country, 'vat_id' => $vatId],
        'address' => array_filter(['line1' => 'Weg 2', 'city' => 'Ort', 'postal_code' => $postalCode, 'country_code' => $country], fn (?string $v): bool => $v !== null),
    ], test()->controller);
}

/** @param array<string, mixed> $changes */
function storyLine(string $quantity, string $price, string $class = 'standard', array $changes = []): array
{
    return array_replace(['description' => 'Work', 'quantity' => $quantity, 'unit' => 'piece', 'unit_price' => $price, 'rate_class' => $class], $changes);
}

/** @param list<array<string, string>> $lines */
function storyDraft(array $lines, ?Company $company = null): Invoice
{
    return app(Invoices::class)->draft(($company ?? test()->company)->id, '2026-10-01', '2026-10-31', $lines, test()->controller);
}

/** A seller in Bosnia and Herzegovina enters the fiscal receipt number before issuing. */
function storyIssue(Invoice $invoice): Invoice
{
    if (app(TenantContext::class)->current()->refresh()->country_code === 'BA' && $invoice->kind !== 'cancellation' && $invoice->refresh()->fiscal_reference === null) {
        $invoice->update(['fiscal_reference' => 'BF-TEST']);
    }

    return app(Invoices::class)->finalizeUnseen($invoice, test()->controller);
}

/** Approved time of one person on one billable package in October 2026. */
function storyProject(): Project
{
    $project = Project::query()->create(['number' => 'P-00001', 'name' => 'GG', 'company_id' => test()->company->id, 'status' => 'active', 'billing_model' => 'time_and_material', 'currency' => 'EUR']);
    $employee = storyUser('employee');
    ProjectMember::query()->create(['project_id' => $project->id, 'user_id' => $employee->id, 'project_role_id' => ProjectRole::query()->where('key', 'project_member')->firstOrFail()->id]);
    $package = app(WorkBreakdown::class)->add($project, ['name' => 'Consulting', 'billable' => true], null);
    app(Rates::class)->add('tenant', null, '100', 'EUR', '2026-01-01', test()->controller);
    foreach (['2026-10-05' => 30, '2026-10-06' => 30] as $date => $minutes) {
        $entry = app(Timesheets::class)->book($employee, $package->id, $date, $minutes, 'Analysis');
        app(Timesheets::class)->submitWeek($employee, $date);
        app(Timesheets::class)->approve(test()->controller, [$entry->id]);
    }

    return $project;
}

/**
 * The HTML the PDF of an issued document is made of, with the values it was
 * rendered with. The download serves the original stored at issue (S-0972),
 * so the rendering of issue is run again here.
 *
 * @return array{0: string, 1: array<string, mixed>}
 */
function storyDocument(Invoice $invoice): array
{
    $views = [];
    View::composer('invoices::invoice', function ($view) use (&$views): void {
        $views[] = $view;
    });
    test()->actingAs(test()->controller)->get("/invoices/{$invoice->id}/pdf")->assertOk();
    app(InvoicePdf::class)->render($invoice);
    expect($views)->not->toBeEmpty();
    $view = $views[0];

    return [$view->render(), $view->getData()];
}

// S-0960 Domestic invoice with VAT in Bosnia and Herzegovina.
it('issues a domestic invoice in Bosnia and Herzegovina in Bosnian by default, with PDV of 17 % on every line', function () {
    $this->tenant->update(['country_code' => 'BA', 'base_currency' => 'BAM']);
    $default = $this->actingAs($this->controller)->get('/crm/companies')->inertiaProps('form.defaults.locale');
    expect($default)->toBe('bs');

    $customer = app(Companies::class)->create([
        'company' => ['name' => 'Primjer Kupac d.o.o.', 'kind' => 'customer', 'document_locale' => $default, 'currency' => 'BAM', 'payment_days' => 14, 'einvoice_format' => 'pdf'],
        'tax' => ['tax_status' => 'domestic', 'country_code' => 'BA', 'vat_id' => null, 'tax_number' => '4200000000000'],
        'address' => ['line1' => 'IzmiÅ¡ljena ulica 1', 'city' => 'Primjergrad', 'postal_code' => '00000', 'country_code' => 'BA'],
    ], $this->controller);
    $invoice = storyIssue(storyDraft([storyLine('1', '1500'), storyLine('1', '333.33')], $customer));
    $content = $invoice->content();

    expect([$invoice->locale, $invoice->currency, $invoice->net_minor, $invoice->tax_minor, $invoice->gross_minor])->toBe(['bs', 'BAM', 183333, 31167, 214500])
        ->and(array_column($content['lines'], 'rate_ppm'))->toBe([170000, 170000])
        ->and(array_column($content['lines'], 'tax_case'))->toBe(['BA_DOMESTIC_STANDARD', 'BA_DOMESTIC_STANDARD'])
        ->and(array_column($content['groups'], 'tax_minor'))->toBe([31167])
        ->and($content['labels']['invoices:document.invoice'])->toBe('Faktura');
});

// Seller in Bosnia and Herzegovina, business customer in the EU with a VAT ID: the recipient
// is liable for VAT, so every EU customer gets the reverse charge notice, not only Germany.
it('notes reverse charge on invoices from Bosnia and Herzegovina to EU businesses', function () {
    $this->tenant->update(['country_code' => 'BA', 'base_currency' => 'BAM']);
    storySeller(['vat_id' => '123456789012', 'tax_number' => null]);
    $notices = fn (string $status, string $country, ?string $vatId): array => app(Invoices::class)->preview(storyDraft([storyLine('1', '100')], storyCompany($status, $country, $vatId)))['notices'];

    expect($notices('eu_business', 'AT', 'ATU12345678'))->toBe(['invoices:legal_notice.ba_export_service', 'invoices:legal_notice.reverse_charge'])
        // Germany gets the note in the languages of the document and its own wording for a German one.
        ->and($notices('eu_business', 'DE', 'DE123456789'))->toBe(['invoices:legal_notice.ba_export_service', 'invoices:legal_notice.reverse_charge', 'invoices:legal_notice.reverse_charge_de'])
        // An exempt business is liable as well.
        ->and($notices('exempt', 'DE', 'DE123456789'))->toBe(['invoices:legal_notice.ba_export_service', 'invoices:legal_notice.reverse_charge', 'invoices:legal_notice.reverse_charge_de'])
        ->and($notices('non_eu_business', 'RS', null))->toBe(['invoices:legal_notice.ba_export_service']);
});

// S-0960 Mandatory fields per pack (customer address and service period; seller tax data is in InvoiceTest).
it('blocks issuing without customer address or service period and says so on the draft', function () {
    $invoice = storyDraft([storyLine('1', '100')]);
    Address::query()->where('owner_type', 'company')->where('owner_id', $this->company->id)->delete();

    expect(app(Invoices::class)->preview($invoice)['problems'])->toContain('customer_address');
    expect(array_column($this->actingAs($this->controller)->get("/invoices/{$invoice->id}")->inertiaProps('invoice.problems'), 'text'))->toContain('The customer has no billing address.');
    $this->post("/invoices/{$invoice->id}/finalize", ['seen' => str_repeat('0', 64)])->assertSessionHasErrors('invoice');
    expect($invoice->refresh()->number)->toBeNull();

    $withoutCode = storyDraft([storyLine('1', '100')], storyCompany('domestic', 'DE', null, ['name' => 'Customer without code'], null));
    expect(app(Invoices::class)->preview($withoutCode)['problems'])->toContain('customer_postal_code');

    $this->post('/invoices', ['company_id' => $this->company->id, 'lines' => [storyLine('1', '1')]])->assertSessionHasErrors(['service_from', 'service_to']);
    expect(Invoice::query()->count())->toBe(2)->and(NumberSequence::query()->where('document_type', 'invoice')->exists())->toBeFalse();
});

// S-0960 Packs are data: rates with validity dates, notices as strings per language.
it('takes a rate only from the day it is valid and refuses before it', function () {
    $context = fn (string $date): TaxContext => new TaxContext('DE', 'registered', 'DE', 'domestic', false, 'standard', $date);
    expect(app(TaxEngine::class)->decide($context('2021-01-01'))->ratePpm)->toBe(190000);

    $reason = null;
    try {
        app(TaxEngine::class)->decide($context('2020-12-31'));
    } catch (TaxReviewRequired $e) {
        $reason = $e->reason;
    }
    expect($reason)->toBe('rate_class');
});

it('has every legal notice of the tax cases as a text of its own in Bosnian, English and German', function () {
    $notices = array_values(array_filter(array_map(fn (TaxCase $c): ?string => $c->notice(), TaxCase::cases())));
    $texts = [];
    foreach (['bs', 'en', 'de'] as $locale) {
        $texts[$locale] = app(Pdf::class)->labels(['invoices:legal_notice.'], $locale);
        expect(array_keys($texts[$locale]))->toContain(...$notices);
    }
    foreach ($notices as $notice) {
        expect($texts['bs'][$notice])->not->toBe($texts['en'][$notice])->and($texts['de'][$notice])->not->toBe($texts['en'][$notice]);
    }
});

// S-0961 Invoice from time: the customer's document language and currency; no double billing is in InvoiceTest.
it('drafts from approved time in the document language of the customer', function () {
    $this->company->update(['document_locale' => 'de']);
    $project = storyProject();
    $this->actingAs($this->controller)->post('/invoices/from-time', ['project_id' => $project->id, 'period_from' => '2026-10-01', 'period_to' => '2026-10-31'])->assertSessionHasNoErrors();
    $invoice = Invoice::query()->sole();

    expect([$invoice->status, $invoice->number, $invoice->locale, $invoice->currency, $invoice->net_minor])->toBe(['draft', null, 'de', 'EUR', 10000]);
});

// S-0961 Fixed price invoice and S-0961 Draft is editable, totals are exact.
it('drafts free lines over HTTP and shows exact totals and the tax summary after each change', function () {
    $data = fn (array $lines): array => ['company_id' => $this->company->id, 'service_from' => '2026-10-01', 'service_to' => '2026-10-31', 'lines' => $lines];
    $this->actingAs(storyUser('employee'))->post('/invoices', $data([storyLine('1', '1')]))->assertForbidden();
    expect(Invoice::query()->count())->toBe(0);

    $this->actingAs($this->controller)->post('/invoices', $data([storyLine('2', '1250.50', changes: ['unit' => 'day', 'description' => 'Fixed price stage 1']), storyLine('1', '99.99', 'reduced', ['unit' => 'flat', 'description' => 'Handbook'])]))->assertSessionHasNoErrors();
    $invoice = Invoice::query()->sole();
    $show = fn (): array => $this->get("/invoices/{$invoice->id}")->inertiaProps('invoice');

    $before = $show();
    expect([$invoice->number, $invoice->net_minor])->toBe([null, 260099])
        ->and(array_column($before['lines'], 'net_minor'))->toBe([250100, 9999])
        ->and(array_column($before['groups'], 'tax_minor'))->toBe([47519, 700])
        ->and($before['gross_minor'])->toBe(308318);

    $this->put("/invoices/{$invoice->id}", ['service_from' => '2026-10-01', 'service_to' => '2026-10-31', 'lines' => [storyLine('3', '33.33')]])->assertSessionHasNoErrors();
    $after = $show();
    expect($after['net_minor'])->toBe(9999)->and(array_column($after['groups'], 'tax_minor'))->toBe([1900])->and($after['gross_minor'])->toBe(11899);
});

it('saves lines, texts, reference and discount of a draft in one request, or none of them', function () {
    $this->actingAs($this->controller)->post('/invoices', ['company_id' => $this->company->id, 'service_from' => '2026-10-01', 'service_to' => '2026-10-31', 'lines' => [storyLine('1', '100')]])->assertSessionHasNoErrors();
    $invoice = Invoice::query()->sole();
    $show = fn (): array => $this->get("/invoices/{$invoice->id}")->inertiaProps('invoice');
    $body = ['service_from' => '2026-10-01', 'service_to' => '2026-10-31', 'lines' => [storyLine('2', '100')], 'intro' => 'Dear customer', 'closing' => 'Thank you', 'po_number' => 'PO-77', 'ship_to' => null, 'discount' => '10'];

    $this->put("/invoices/{$invoice->id}", [...$body, 'discount' => 'abc'])->assertSessionHasErrors('discount');
    expect($show()['net_minor'])->toBe(10000)->and($show()['intro'])->toBeEmpty();

    $this->put("/invoices/{$invoice->id}", $body)->assertSessionHasNoErrors();
    expect($show())->toMatchArray(['intro' => 'Dear customer', 'closing' => 'Thank you', 'po_number' => 'PO-77', 'discount_ppm' => 100000, 'net_minor' => 18000]);
});

it('keeps the delivery address or the reference of a draft when only the other one is sent', function () {
    $this->actingAs($this->controller)->post('/invoices', ['company_id' => $this->company->id, 'service_from' => '2026-10-01', 'service_to' => '2026-10-31', 'lines' => [storyLine('1', '100')]])->assertSessionHasNoErrors();
    $invoice = Invoice::query()->sole();
    $body = ['service_from' => '2026-10-01', 'service_to' => '2026-10-31', 'lines' => [storyLine('1', '100')]];
    $shipTo = ['line1' => 'Weg 9', 'city' => 'Ort', 'country_code' => 'DE'];
    $this->put("/invoices/{$invoice->id}", [...$body, 'po_number' => 'PO-1', 'ship_to' => $shipTo])->assertSessionHasNoErrors();

    $this->put("/invoices/{$invoice->id}", [...$body, 'po_number' => 'PO-2'])->assertSessionHasNoErrors();
    expect($invoice->refresh()->po_number)->toBe('PO-2')->and($invoice->ship_to['line1'] ?? null)->toBe('Weg 9');

    $this->put("/invoices/{$invoice->id}", [...$body, 'ship_to' => [...$shipTo, 'line1' => 'Weg 10']])->assertSessionHasNoErrors();
    expect($invoice->refresh()->po_number)->toBe('PO-2')->and($invoice->ship_to['line1'] ?? null)->toBe('Weg 10');

    // A value sent empty is taken off.
    $this->put("/invoices/{$invoice->id}", [...$body, 'po_number' => null, 'ship_to' => null])->assertSessionHasNoErrors();
    expect([$invoice->refresh()->po_number, $invoice->ship_to])->toBe([null, null]);
});

it('saves the reference and the delivery address of a draft on their own route, and refuses an empty address', function () {
    $this->actingAs($this->controller)->post('/invoices', ['company_id' => $this->company->id, 'service_from' => '2026-10-01', 'service_to' => '2026-10-31', 'lines' => [storyLine('1', '100')]])->assertSessionHasNoErrors();
    $invoice = Invoice::query()->sole();

    $this->put("/invoices/{$invoice->id}/references", ['ship_to' => ['line1' => 'Weg 9', 'city' => 'Ort', 'country_code' => 'DE']])->assertSessionHasNoErrors()->assertRedirect();
    $this->put("/invoices/{$invoice->id}/references", ['po_number' => 'PO-1'])->assertSessionHasNoErrors()->assertRedirect();
    expect($invoice->refresh()->po_number)->toBe('PO-1')->and($invoice->ship_to['line1'] ?? null)->toBe('Weg 9');

    $this->put("/invoices/{$invoice->id}/references", ['ship_to' => []])->assertSessionHasErrors('ship_to');
    expect($invoice->refresh()->ship_to['line1'] ?? null)->toBe('Weg 9');
});

it('refuses lines that bring a discounted draft below zero, although no discount is sent, and keeps the draft as it was', function () {
    $this->actingAs($this->controller)->post('/invoices', ['company_id' => $this->company->id, 'service_from' => '2026-10-01', 'service_to' => '2026-10-31', 'lines' => [storyLine('1', '100')]])->assertSessionHasNoErrors();
    $invoice = Invoice::query()->sole();
    $show = fn (): array => $this->get("/invoices/{$invoice->id}")->inertiaProps('invoice');
    $this->put("/invoices/{$invoice->id}", ['service_from' => '2026-10-01', 'service_to' => '2026-10-31', 'lines' => [storyLine('1', '100')], 'discount' => '10'])->assertSessionHasNoErrors();

    $this->put("/invoices/{$invoice->id}", ['service_from' => '2026-10-01', 'service_to' => '2026-10-31', 'lines' => [storyLine('1', '-50')]])->assertSessionHasErrors('discount');
    expect($show())->toMatchArray(['discount_ppm' => 100000, 'net_minor' => 9000]);
});

// S-0961 Removing a draft releases time entries: and no number was consumed.
it('uses no number for a discarded draft', function () {
    $project = storyProject();
    $post = fn () => $this->actingAs($this->controller)->post('/invoices/from-time', ['project_id' => $project->id, 'period_from' => '2026-10-01', 'period_to' => '2026-10-31']);
    $post()->assertSessionHasNoErrors();
    $this->delete('/invoices/'.Invoice::query()->sole()->id)->assertSessionHasNoErrors();
    expect(Invoice::query()->count())->toBe(0);

    $post()->assertSessionHasNoErrors();
    expect(storyIssue(Invoice::query()->sole())->number)->toBe('INV-2026-0001');
});

// The draft as a document under a "Draft" mark: stored nowhere, no number used.
it('shows a draft as a PDF without using a number or storing anything, and only a draft', function () {
    $draft = storyDraft([storyLine('1', '100')]);
    $this->actingAs(storyUser('employee'))->get("/invoices/{$draft->id}/draft-preview")->assertForbidden();

    $response = $this->actingAs($this->controller)->get("/invoices/{$draft->id}/draft-preview")->assertOk();
    expect($response->headers->get('Content-Type'))->toBe('application/pdf')
        ->and(str_starts_with((string) $response->getContent(), '%PDF'))->toBeTrue()
        // The mark across the page: a graphics state with its transparency.
        ->and(str_contains((string) $response->getContent(), '/ca 0.12'))->toBeTrue()
        ->and($response->headers->get('Cache-Control'))->toContain('no-store');

    // Looking at it changed nothing: still a draft without a number, and the first issue gets the first number.
    $fresh = $draft->fresh();
    expect([$fresh->status, $fresh->number, $fresh->snapshot])->toBe(['draft', null, null])
        ->and(storyIssue($draft)->number)->toBe('INV-2026-0001');

    // An issued invoice has its own original, never a preview.
    $this->get("/invoices/{$draft->id}/draft-preview")->assertNotFound();

    // A draft that is no invoice (a credit note) has no such preview either; and nothing was written by looking.
    $credit = storyDraft([storyLine('1', '100')]);
    $credit->update(['kind' => 'credit_note']);
    $rows = fn (): array => [Invoice::query()->count(), AuditEntry::query()->where('action', 'like', 'invoices.%')->count()];
    $before = $rows();
    $this->get("/invoices/{$credit->id}/draft-preview")->assertNotFound();
    $open = storyDraft([storyLine('1', '100')]);
    $before = $rows();
    $this->get("/invoices/{$open->id}/draft-preview")->assertOk();
    expect($rows())->toBe($before)->and($open->fresh()->locale)->toBe($open->locale);
});

// S-0963 Finalized invoice is immutable: the change is refused and cancelling is offered.
it('refuses a change of an issued invoice and offers to cancel it', function () {
    $invoice = storyIssue(storyDraft([storyLine('1', '100')]));
    $this->actingAs($this->controller)->put("/invoices/{$invoice->id}", ['service_from' => '2026-10-01', 'service_to' => '2026-10-31', 'lines' => [storyLine('2', '100')]])
        ->assertSessionHasErrors(['invoice' => 'This invoice is issued and can no longer be changed.']);
    $page = $this->get("/invoices/{$invoice->id}");
    expect($page->inertiaProps('can.cancel'))->toBeTrue()->and($page->inertiaProps('invoice.cancelled_by'))->toBeNull()
        ->and(Invoice::query()->sole()->gross_minor)->toBe(11900);
});

// S-0963 No deletion (hash and audit); the stored originals of S-0972 are in ArchiveTest.php.
it('seals issued documents with the SHA-256 hash of what was issued, XML included, and audits it', function () {
    $this->company->update(['einvoice_format' => 'zugferd']);
    $invoice = storyIssue(storyDraft([storyLine('1', '100')]));

    expect($invoice->content_hash)->toBe(hash('sha256', (string) $invoice->snapshot))
        ->and($invoice->content()['xml'])->toBeString()
        ->and(AuditEntry::query()->where('action', 'invoices.finalized')->sole()->contextData()['hash'])->toBe($invoice->content_hash);
    expect($this->actingAs($this->controller)->get("/invoices/{$invoice->id}/xml")->assertOk()->getContent())->toBe($invoice->content()['xml']);

    $cancellation = app(Invoices::class)->cancel($invoice, $this->controller);
    expect($cancellation->content_hash)->toBe(hash('sha256', (string) $cancellation->snapshot))
        ->and(AuditEntry::query()->where('action', 'invoices.cancelled')->sole()->contextData()['hash'])->toBe($cancellation->content_hash);
});

// S-0964 Mandatory content.
it('prints seller, buyer, both VAT IDs, number, dates, period, lines, notices, terms and bank details', function () {
    $invoice = storyIssue(storyDraft([storyLine('40', '100', changes: ['unit' => 'hour', 'description' => 'Consulting October'])], storyCompany('eu_business', 'AT', 'ATU12345678')));
    [$html, $data] = storyDocument($invoice);
    $format = $data['format'];
    $content = $invoice->content();

    expect($html)->toContain('Synthetic Seller GmbH')->toContain('Teststr. 1')->toContain('Customer AT')->toContain('Weg 2')
        ->toContain('VAT ID: DE999999999')->toContain('VAT ID: ATU12345678')->toContain('Tax number: 99/999/99999')
        ->toContain('Invoice INV-2026-0001')
        ->toContain(e($format->day($content['issue_date'])))
        ->toContain(e($format->day('2026-10-01')))->toContain(e($format->day('2026-10-31')))
        ->toContain('Consulting October')
        ->toContain(e('VAT 0 % on '.$format->money(400000, 'EUR')))
        ->toContain(e($format->money(400000, 'EUR')))
        ->toContain(e($content['notices'][0]))->toContain('Reverse charge')
        ->toContain(e('Please pay by '.$format->day($content['due_date']).'.'))
        ->toContain('Bank: Test Bank')->toContain('IBAN: DE89 3704 0044 0532 0130 00')->toContain('BIC: TESTDEXX');
});

it('names the country in the address in the document language and leaves it out for a client in the seller country', function () {
    [$abroad] = storyDocument(storyIssue(storyDraft([storyLine('1', '100')], storyCompany('eu_business', 'AT', 'ATU12345678'))));
    [$home] = storyDocument(storyIssue(storyDraft([storyLine('1', '100')], storyCompany('domestic', 'DE', null))));
    $buyer = fn (string $html): string => (string) preg_replace('/\s+/', ' ', explode('<h1>', explode('</p>', $html, 2)[1])[0]);

    expect($buyer($abroad))->toContain('Austria')->not->toContain('<br>AT')
        ->and($buyer($home))->not->toContain('Germany')->not->toContain('<br>DE')
        ->and($abroad)->toContain('Teststr. 1')->toContain('Germany');
});

it('prints a tax line for each rate', function () {
    $invoice = storyIssue(storyDraft([storyLine('10', '100'), storyLine('1', '49.99', 'reduced')]));
    [$html, $data] = storyDocument($invoice);
    $format = $data['format'];

    expect($html)->toContain(e('VAT 19 % on '.$format->money(100000, 'EUR')))->toContain(e($format->money(19000, 'EUR')))
        ->toContain(e('VAT 7 % on '.$format->money(4999, 'EUR')))->toContain(e($format->money(350, 'EUR')))
        ->toContain(e($format->money(124349, 'EUR')));
});

// S-0964 Language independent of the creator.
it('issues in the document language of the customer, whatever language the person uses', function () {
    $this->controller->update(['locale' => 'bs']);
    $invoice = storyDraft([storyLine('40', '100')], storyCompany('eu_business', 'AT', 'ATU12345678'));
    $this->actingAs($this->controller)->post("/invoices/{$invoice->id}/finalize", ['seen' => app(Invoices::class)->preview($invoice)['seen']])->assertSessionHasNoErrors();
    $invoice->refresh();
    $content = $invoice->content();
    [$html] = storyDocument($invoice);

    expect($content['labels']['invoices:document.invoice'])->toBe('Invoice')
        ->and($content['notices'][0])->toStartWith('Reverse charge: the recipient')
        ->and($html)->toContain('Invoice INV-2026-0001')->toContain('Service period')->not->toContain('Faktura')->not->toContain('Prijenos porezne obaveze');
});

// S-0970 Validation before sending (schema in PHP) and Readable errors (in the user's language).
it('never seals an e-invoice that fails the schema, and says so in the language of the person', function () {
    $this->company->update(['einvoice_format' => 'zugferd']);
    $content = storyIssue(storyDraft([storyLine('2', '100')]))->content();
    $broken = (string) preg_replace('#(<ram:BilledQuantity[^>]*>)[^<]*#', '${1}two', $content['xml'], 1);
    expect(app(EInvoice::class)->validate($content['xml']))->toBe([])->and(app(EInvoice::class)->validate($broken))->not->toBe([]);

    $content['lines'][0]['quantity'] = 'two';
    app()->setLocale('bs');
    $refused = null;
    try {
        app(EInvoice::class)->write($content);
    } catch (ValidationException $e) {
        $refused = $e;
    }
    expect($refused)->not->toBeNull()
        // The code and the place, in the language of the person, never what stands there (S-1824).
        ->and($refused?->errors()['invoice'][0])->toStartWith('E-faktura ne bi bila ispravna')->toContain('XSD-')->toContain('BilledQuantity')->not->toContain('two');
});

// S-0937 Demo dataset: people, three months, synthetic data, demo rates (companies, projects, reports and drafts are in InvoiceTest).
it('installs eight synthetic people, three months of approved time and the demo rates', function () {
    Company::query()->toBase()->delete();
    $users = User::query()->count();
    $this->artisan('projektrack:demo', ['tenant' => $this->tenant->slug])->assertSuccessful();
    app(TenantContext::class)->set($this->tenant);

    $months = TimeEntry::query()->pluck('work_date')->map(fn (mixed $d): string => substr(is_string($d) ? $d : $d->toDateString(), 0, 7))->unique()->sort()->values()->all();
    expect(User::query()->count() - $users)->toBe(8)
        ->and(User::query()->where('name', 'like', 'Demo %')->pluck('email')->every(fn (string $e): bool => str_ends_with($e, '@example.test')))->toBeTrue()
        ->and($months)->toBe(['2026-08', '2026-09', '2026-10'])
        ->and(TimeEntry::query()->where('status', '!=', 'approved')->count())->toBe(0)
        ->and(Contact::query()->pluck('email_normalized')->every(fn (?string $e): bool => str_ends_with((string) $e, '@example.test')))->toBeTrue()
        ->and(RateRule::query()->pluck('rate')->map(fn (mixed $r): int => (int) $r)->sort()->values()->all())->toBe([80, 100, 130]);
    foreach (Company::query()->get() as $company) {
        $tax = $company->taxProfiles()->sole();
        expect($company->name)->toStartWith('Primjer Klijent')->and($tax->vat_id)->toBeNull()->and($tax->tax_number)->toStartWith('000000000000');
    }
});

// S-0937 Remove sample data: no numbering sequence is consumed.
it('consumes no invoice number with sample data', function () {
    Company::query()->toBase()->delete();
    $this->artisan('projektrack:demo', ['tenant' => $this->tenant->slug])->assertSuccessful();
    app(TenantContext::class)->set($this->tenant);
    expect(Invoice::query()->count())->toBe(2)->and(NumberSequence::query()->where('document_type', 'invoice')->exists())->toBeFalse();

    expect(storyIssue(storyDraft([storyLine('1', '100')], storyCompany('domestic', 'DE', null, ['name' => 'First real customer'])))->number)->toBe('INV-2026-0001');
});

// Accountant, 16.12.2026: a seller in Bosnia and Herzegovina outside the VAT system, billing a business in Germany in euros.
it('says on the document of a seller outside the VAT system where it was issued, its fiscal receipt, the total in KM and both notices in two languages', function () {
    $this->tenant->update(['country_code' => 'BA', 'base_currency' => 'BAM']);
    storySeller(['vat_id' => null, 'tax_number' => '4200000000000', 'vat_status' => 'not_registered', 'city' => 'Primjergrad']);
    $customer = storyCompany('eu_business', 'DE', 'DE123456789', ['document_locale' => 'de']);
    $draft = storyDraft([storyLine('1', '1000')], $customer);
    // Entered on the draft, with no reason while it is still being filled in.
    $this->actingAs($this->controller)->put("/invoices/{$draft->id}/fiscal-reference", ['fiscal_reference' => 'FR-TEST-1'])->assertSessionHasNoErrors();
    $this->put("/invoices/{$draft->id}/fiscal-reference", ['fiscal_reference' => 'FR-TEST-2'])->assertSessionHasNoErrors();

    $text = fn (string $id, string $locale): string => app(Pdf::class)->labels(['invoices:legal_notice.'], $locale)["invoices:legal_notice.{$id}"];
    // The screen shows before the issue what the document will say in Bosnian (BL-107).
    expect($this->get("/invoices/{$draft->id}")->inertiaProps('invoice.notices'))->toContain($text('ba_not_registered', 'bs'), $text('ba_export_service', 'bs'));

    $invoice = storyIssue($draft->refresh());
    $content = $invoice->content();
    expect($content['notices'])->toBe([
        $text('ba_not_registered', 'de'), $text('ba_export_service', 'de'), $text('reverse_charge_de', 'de'),
        $text('ba_not_registered', 'bs'), $text('ba_export_service', 'bs'), $text('reverse_charge', 'bs'),
    ])
        ->and([$content['place_of_issue'], $content['fiscal_reference']])->toBe(['Primjergrad', 'FR-TEST-2'])
        ->and($content['counter'])->toBe(['currency' => 'BAM', 'date' => '2026-11-05', 'gross_minor' => 195583, 'rate' => '1.95583'])
        ->and($content['groups'][0]['category'])->toBe('AE');

    [$html] = storyDocument($invoice);
    expect($html)->toContain('Primjergrad')->toContain('FR-TEST-2')->toContain('1.955,83');

    // Another document: its own place and counter value, not the receipt of the first.
    $cancellation = app(Invoices::class)->cancel($invoice->refresh(), $this->controller)->content();
    expect($cancellation)->not->toHaveKey('fiscal_reference')
        ->and($cancellation['place_of_issue'])->toBe('Primjergrad')
        ->and($cancellation['counter']['gross_minor'])->toBe(-195583);
});

it('counts invoices in euros in the result of the period at the rate sealed in them, and names what is left out (S-1833)', function () {
    app(TenantModules::class)->enable('expenses');
    app()->forgetScopedInstances();
    $this->tenant->update(['country_code' => 'BA', 'base_currency' => 'BAM']);
    storySeller(['vat_id' => null, 'tax_number' => '4200000000000', 'vat_status' => 'not_registered', 'city' => 'Primjergrad']);
    $customer = storyCompany('eu_business', 'DE', 'DE123456789', ['document_locale' => 'de']);
    $issue = function (string $price, string $text = 'Work') use ($customer): Invoice {
        $draft = storyDraft([[...storyLine('1', $price), 'description' => $text]], $customer);
        $draft->update(['fiscal_reference' => 'FR-TEST-1']);

        return storyIssue($draft->refresh());
    };
    $result = function (): array {
        app()->forgetScopedInstances();
        $result = $this->actingAs($this->controller)->get('/dashboard')->assertOk()->inertiaProps('result');

        return [$result['totals']['income'], $result['converted'], $result['partial']];
    };
    expect($result())->toBe([0, false, false]);
    $first = $issue('1000');
    expect($result())->toBe([195_583, true, false]);
    // A cancellation takes the same amount off again.
    app(Invoices::class)->cancel($first->refresh(), $this->controller);
    $issue('0.01');
    expect($result())->toBe([2, true, false]);

    // Without a sealed rate it is left out, also when a text of a person looks like one.
    $old = $issue('500', '"counter":{"currency":"BAM"');
    $content = $old->content();
    unset($content['counter']);
    $json = json_encode($content, JSON_THROW_ON_ERROR);
    DB::table('invoices')->where('id', $old->id)->update(['snapshot' => $json, 'content_hash' => hash('sha256', $json)]);
    expect($result())->toBe([2, true, true]);
});

it('adds the Bosnian notice to an English document of a seller in Bosnia and Herzegovina (S-1715)', function () {
    $this->tenant->update(['country_code' => 'BA', 'base_currency' => 'BAM']);
    storySeller(['vat_id' => null, 'tax_number' => '4200000000000', 'vat_status' => 'not_registered', 'city' => 'Primjergrad']);
    $invoice = storyIssue(storyDraft([storyLine('1', '1000')], storyCompany('eu_business', 'DE', 'DE123456789', ['document_locale' => 'en'])));

    $text = fn (string $id, string $locale): string => app(Pdf::class)->labels(['invoices:legal_notice.'], $locale)["invoices:legal_notice.{$id}"];
    $notices = $invoice->content()['notices'];
    expect($notices)->toContain($text('ba_not_registered', 'en'), $text('ba_not_registered', 'bs'))
        ->and($text('ba_not_registered', 'en'))->not->toBe($text('ba_not_registered', 'bs'));
    [$html] = storyDocument($invoice);
    expect(html_entity_decode($html, ENT_QUOTES | ENT_HTML5))->toContain($text('ba_not_registered', 'en'))->toContain($text('ba_not_registered', 'bs'));
});

it('asks for the VAT ID of an EU business before an e-invoice of a seller outside the VAT system', function () {
    $this->tenant->update(['country_code' => 'BA', 'base_currency' => 'BAM']);
    storySeller(['vat_id' => null, 'tax_number' => '4200000000000', 'vat_status' => 'not_registered']);
    $problems = fn (string $format): array => app(Invoices::class)->preview(storyDraft([storyLine('1', '100')], storyCompany('eu_business', 'DE', null, ['einvoice_format' => $format])))['problems'];

    expect($problems('zugferd'))->toContain('tax_vat_id_missing')->and($problems('pdf'))->not->toContain('tax_vat_id_missing');
});

it('keeps a domestic document of a seller outside the VAT system to the one notice', function () {
    $this->tenant->update(['country_code' => 'BA', 'base_currency' => 'BAM']);
    storySeller(['vat_id' => null, 'tax_number' => '4200000000000', 'vat_status' => 'not_registered']);
    $preview = app(Invoices::class)->preview(storyDraft([storyLine('1', '100')], storyCompany('domestic', 'BA', '123456789012', ['currency' => 'BAM', 'document_locale' => 'bs'])));

    expect($preview['notices'])->toBe(['invoices:legal_notice.ba_not_registered']);
});

it('lets the fiscal receipt number of a draft be taken out again, but not that of an issued document', function () {
    $draft = storyDraft([storyLine('1', '100')]);
    $url = "/invoices/{$draft->id}/fiscal-reference";
    $this->actingAs($this->controller)->put($url, ['fiscal_reference' => 'FR-TYPO'])->assertSessionHasNoErrors();
    $this->put($url, ['fiscal_reference' => ''])->assertSessionHasNoErrors();
    expect($draft->refresh()->fiscal_reference)->toBeNull();

    storyIssue($draft);
    $this->put($url, ['fiscal_reference' => ''])->assertSessionHasErrors('fiscal_reference');
});

it('saves the fiscal receipt number with the rest of a draft, only for who may issue', function () {
    $draft = storyDraft([storyLine('1', '100')]);
    $data = ['service_from' => '2026-10-01', 'service_to' => '2026-10-31', 'lines' => [storyLine('1', '100')]];
    $url = "/invoices/{$draft->id}";
    $this->actingAs($this->controller)->put($url, [...$data, 'fiscal_reference' => 'FR-TEST-1'])->assertSessionHasNoErrors();
    // Saved again unchanged, and left out altogether: the number stays and its history has one entry.
    $this->put($url, [...$data, 'fiscal_reference' => 'FR-TEST-1'])->assertSessionHasNoErrors();
    $this->put($url, $data)->assertSessionHasNoErrors();
    expect($draft->refresh()->fiscal_reference)->toBe('FR-TEST-1')
        ->and(AuditEntry::query()->where('action', 'invoices.fiscal_reference')->count())->toBe(1);

    app(RoleManager::class)->grant(Role::query()->where('key', 'employee')->firstOrFail(), ['invoices.view', 'invoices.create']);
    $this->actingAs(storyUser('employee'))->put($url, [...$data, 'fiscal_reference' => 'FR-OTHER'])->assertForbidden();
    $this->put($url, $data)->assertSessionHasNoErrors();
    expect($draft->refresh()->fiscal_reference)->toBe('FR-TEST-1');

    $this->actingAs($this->controller)->put($url, [...$data, 'fiscal_reference' => ''])->assertSessionHasNoErrors();
    expect($draft->refresh()->fiscal_reference)->toBeNull();

    // The editor saves drafts only: an issued document keeps what it has.
    $issued = storyIssue($draft);
    $this->put($url, [...$data, 'fiscal_reference' => 'FR-LATE'])->assertSessionHasErrors();
    expect($issued->refresh()->fiscal_reference)->toBeNull();
});

it('saves the fiscal receipt number of a draft with the rest without asking for the password (S-1712)', function () {
    $draft = storyDraft([storyLine('1', '100')]);
    $data = ['service_from' => '2026-10-01', 'service_to' => '2026-10-31', 'lines' => [storyLine('1', '100')]];
    $url = "/invoices/{$draft->id}";
    $this->withSession(['auth.password_confirmed_at' => 0]);

    $this->actingAs($this->controller)->put($url, [...$data, 'fiscal_reference' => 'FR-TEST-1'])->assertSessionHasNoErrors();
    $this->put($url, [...$data, 'fiscal_reference' => ''])->assertSessionHasNoErrors();
    expect($draft->refresh()->fiscal_reference)->toBeNull();
    $this->put($url, [...$data, 'fiscal_reference' => 'FR-TEST-2'])->assertSessionHasNoErrors();
    expect($draft->refresh()->fiscal_reference)->toBe('FR-TEST-2');
});

// BL-106: from 90,000 KM of the calendar year, before the threshold of 100,000 KM.
it('warns a seller outside the VAT system when the invoices of the year reach 90,000 KM', function () {
    $this->tenant->update(['country_code' => 'BA', 'base_currency' => 'BAM']);
    storySeller(['vat_id' => null, 'tax_number' => '4200000000000', 'vat_status' => 'not_registered']);
    $company = storyCompany('domestic', 'BA', '123456789012', ['document_locale' => 'bs']);
    $warns = fn (): bool => in_array('vat_threshold', app(Invoices::class)->preview(storyDraft([storyLine('1', '1')], $company))['warnings'], true);

    // 46,000 EUR are 89,968.18 KM.
    $large = storyIssue(storyDraft([storyLine('1', '46000')], $company));
    expect($warns())->toBeFalse()
        // One draft alone can take the year past 100,000 KM: 5,200 EUR are 10,170 KM.
        ->and(app(Invoices::class)->preview(storyDraft([storyLine('1', '5200')], $company))['warnings'])->toContain('vat_threshold_crossed');
    storyIssue(storyDraft([storyLine('1', '20')], $company));
    expect($warns())->toBeTrue();

    // A cancelled invoice is not turnover.
    app(Invoices::class)->cancel($large->refresh(), $this->controller);
    expect($warns())->toBeFalse();
});

it('counts only the invoices of its own tenant towards the threshold', function () {
    storyIssue(storyDraft([storyLine('1', '100000')]));
    $turnover = fn (): mixed => (new ReflectionMethod(Invoices::class, 'turnoverInBam'))->invoke(app(Invoices::class));
    expect($turnover()[0])->toBeGreaterThan(0);

    app(TenantContext::class)->run(Tenant::factory()->create(), fn () => expect($turnover())->toBe([0, true]));
});

it('does not let the cancellation of an invoice of last year lower the turnover of this year', function () {
    $this->tenant->update(['country_code' => 'BA', 'base_currency' => 'BAM']);
    storySeller(['vat_id' => null, 'tax_number' => '4200000000000', 'vat_status' => 'not_registered']);
    $company = storyCompany('domestic', 'BA', '123456789012', ['document_locale' => 'bs']);
    $this->travelTo('2026-12-28 09:00:00');
    $old = storyIssue(storyDraft([storyLine('1', '10000')], $company));

    $this->travelTo('2027-01-05 09:00:00');
    app(Invoices::class)->cancel($old->refresh(), $this->controller);
    // 46,020 EUR are 90,007 KM.
    storyIssue(storyDraft([storyLine('1', '46020')], $company));

    expect(app(Invoices::class)->preview(storyDraft([storyLine('1', '1')], $company))['warnings'])->toContain('vat_threshold');
});

it('says when an invoice of the year could not be counted in KM, and counts it through the euro', function () {
    $this->tenant->update(['country_code' => 'BA', 'base_currency' => 'BAM']);
    storySeller(['vat_id' => null, 'tax_number' => '4200000000000', 'vat_status' => 'not_registered']);
    $company = storyCompany('domestic', 'BA', '123456789012', ['document_locale' => 'bs', 'currency' => 'USD']);
    storyIssue(storyDraft([storyLine('1', '60000')], $company));
    $warnings = fn (): array => app(Invoices::class)->preview(storyDraft([storyLine('1', '1')], $company))['warnings'];

    expect($warnings())->toContain('vat_threshold_incomplete')->not->toContain('vat_threshold');

    // 60,000 USD are 48,000 EUR are 93,879.84 KM.
    ExchangeRate::query()->create(['from_currency' => 'USD', 'to_currency' => 'EUR', 'rate' => '0.8', 'rate_date' => '2026-11-01', 'created_by' => $this->controller->id]);
    expect($warnings())->toContain('vat_threshold')->not->toContain('vat_threshold_incomplete');
});

it('gives a credit note to a document sealed before these words existed its own words for them', function () {
    $this->tenant->update(['country_code' => 'BA', 'base_currency' => 'BAM']);
    storySeller(['vat_id' => null, 'tax_number' => '4200000000000', 'vat_status' => 'not_registered', 'city' => 'Primjergrad']);
    $invoice = storyIssue(storyDraft([storyLine('1', '100')], storyCompany('eu_business', 'DE', 'DE123456789', ['einvoice_format' => 'zugferd'])));
    $old = $invoice->content();
    unset($old['labels']['invoices:document.place_of_issue'], $old['labels']['invoices:document.counter_value'], $old['place_of_issue'], $old['counter']);
    $snapshot = CanonicalJson::encode($old);
    DB::table('invoices')->where('id', $invoice->id)->update(['snapshot' => $snapshot, 'content_hash' => hash('sha256', $snapshot)]);

    $xml = app(Invoices::class)->credit($invoice->refresh(), [1 => 1000], 'Synthetic reason', $this->controller)->content()['xml'];
    // Stated positive like every amount of a credit note in the XML.
    expect($xml)->not->toContain('-19.56 BAM')->toContain('19.56 BAM');

    expect($xml)->toContain('Place of issue: Primjergrad')->toContain('BAM (1 EUR = 1.95583 BAM')->not->toContain('<ram:Content>: ');
});

it('notices a fiscal receipt number that changed after the preview', function () {
    $draft = storyDraft([storyLine('1', '100')]);
    $seen = fn (): ?string => app(Invoices::class)->preview($draft->refresh())['seen'];
    $before = $seen();
    app(Invoices::class)->setFiscalReference($draft, 'FR-TEST-9', null, $this->controller);

    expect($seen())->not->toBe($before);
});

it('does not ask for a VAT ID of an e-invoice that is billed with local tax instead', function () {
    $this->tenant->update(['country_code' => 'BA', 'base_currency' => 'BAM']);
    storySeller(['vat_id' => '123456789012', 'tax_number' => null]);
    $draft = storyDraft([storyLine('1', '100')], storyCompany('eu_business', 'DE', null, ['einvoice_format' => 'zugferd', 'currency' => 'BAM']));
    expect(app(Invoices::class)->preview($draft)['problems'])->toContain('tax_vat_id_missing');
    app(Invoices::class)->override($draft, TaxCase::BaStandard, 'Agreed with the tax advisor, synthetic.', $this->controller);

    expect(app(Invoices::class)->preview($draft->refresh())['problems'])->not->toContain('tax_vat_id_missing');
});

// S-1707 Who bears the costs of a bank transfer is set on the invoice.

/** The text of the PDF page and of the Word copy of an issued invoice. */
function storyTexts(Invoice $invoice): array
{
    [$html] = storyDocument($invoice);
    $file = (string) tempnam(sys_get_temp_dir(), 'docx');
    file_put_contents($file, app(InvoiceDoc::class)->render($invoice));
    $zip = new ZipArchive;
    $zip->open($file);
    $xml = (string) $zip->getFromName('word/document.xml');
    $zip->close();
    unlink($file);

    return [html_entity_decode(strip_tags($html)), html_entity_decode(strip_tags($xml))];
}

it('gives a new draft the choice of the settings and prints its sentence', function (string $choice, string $sentence) {
    storySeller(['bank_charges' => $choice]);
    $draft = storyDraft([storyLine('1', '100')]);
    expect($draft->bank_charges)->toBe($choice);

    $invoice = storyIssue($draft);
    expect($invoice->content()['bank_charges'])->toBe($choice);
    foreach (storyTexts($invoice) as $text) {
        expect($text)->toContain($sentence);
    }
})->with([
    ['payer', 'All bank charges are paid by the payer; please pay the full amount.'],
    ['shared', 'Each party pays the charges of its own bank.'],
    ['payee', 'All bank charges are paid by the recipient of the payment.'],
]);

it('prints nothing about bank charges while none is chosen', function () {
    $invoice = storyIssue(storyDraft([storyLine('1', '100')]));

    expect($invoice->content())->not->toHaveKey('bank_charges');
    foreach (storyTexts($invoice) as $text) {
        expect(strtolower($text))->not->toContain('bank charges');
    }
});

it('changes the choice on a draft, keeps the amounts and keeps the issued one', function () {
    storySeller(['bank_charges' => 'payer']);
    $draft = storyDraft([storyLine('1', '100')]);
    $before = app(Invoices::class)->preview($draft);

    $this->actingAs($this->controller)->put("/invoices/{$draft->id}/references", ['bank_charges' => 'shared'])->assertSessionHasNoErrors();
    $after = app(Invoices::class)->preview($draft->refresh());
    expect($draft->bank_charges)->toBe('shared')->and($after['seen'])->not->toBe($before['seen'])
        ->and([$after['totals']->netMinor, $after['totals']->taxMinor])->toBe([$before['totals']->netMinor, $before['totals']->taxMinor]);
    // What is not sent stays; what is not one of the three is refused.
    $this->put("/invoices/{$draft->id}/references", ['po_number' => 'PO-1'])->assertSessionHasNoErrors();
    $this->put("/invoices/{$draft->id}/references", ['bank_charges' => 'nobody'])->assertSessionHasErrors('bank_charges');
    expect($draft->refresh()->bank_charges)->toBe('shared');

    $invoice = storyIssue($draft);
    storySeller(['bank_charges' => 'payee']);
    expect($invoice->refresh()->content()['bank_charges'])->toBe('shared')
        ->and(app(Invoices::class)->copy($invoice, $this->controller)->bank_charges)->toBe('shared');
    // A cancellation or a credit note asks for no payment, so it holds no choice either.
    $note = app(Invoices::class)->credit($invoice->refresh(), [1 => 1000], 'Synthetic reason', $this->controller);
    expect($note->content())->not->toHaveKey('bank_charges')
        ->and(app(Invoices::class)->cancel($note, $this->controller, 'Synthetic reason')->content())->not->toHaveKey('bank_charges');
    $cancellation = app(Invoices::class)->cancel($invoice->refresh(), $this->controller);
    expect($cancellation->content())->not->toHaveKey('bank_charges');
    foreach (storyTexts($cancellation) as $text) {
        expect(strtolower($text))->not->toContain('bank charges');
    }
});

it('names the choice in the e-invoice', function () {
    storySeller(['bank_charges' => 'shared']);
    $invoice = storyIssue(storyDraft([storyLine('1', '100')], storyCompany('eu_business', 'AT', 'ATU12345678', ['einvoice_format' => 'zugferd'])));

    expect($invoice->content()['xml'])->toContain('Each party pays the charges of its own bank.');
});

it('leads to the service reports only who may read them (S-1717)', function () {
    $url = function (): ?string {
        app()->forgetScopedInstances();

        return test()->actingAs($this->controller)->get('/invoices')->assertOk()->inertiaProps()['reportsUrl'];
    };
    expect($url())->toBe('/service-reports');
    app(RoleManager::class)->revokePermissions(Role::query()->where('key', 'controller')->firstOrFail(), ['service_reports.view']);
    expect($url())->toBeNull();
});

it('takes the fiscal receipt number of a draft without asking for the password, but not of an issued document (S-1712)', function () {
    $draft = storyDraft([storyLine('1', '100')]);
    $this->withSession(['auth.password_confirmed_at' => 0]);

    $this->actingAs($this->controller)->put("/invoices/{$draft->id}/draft-fiscal", ['fiscal_reference' => 'FR-DRAFT-1'])->assertSessionHasNoErrors()->assertRedirect("/invoices/{$draft->id}");
    expect($draft->refresh()->fiscal_reference)->toBe('FR-DRAFT-1')->and(AuditEntry::query()->where('action', 'invoices.fiscal_reference')->count())->toBe(1);
    // Saved with the rest of the draft as well.
    $this->put("/invoices/{$draft->id}", ['service_from' => '2026-10-01', 'service_to' => '2026-10-31', 'lines' => [storyLine('1', '100')], 'fiscal_reference' => 'FR-DRAFT-2'])->assertSessionHasNoErrors();
    expect($draft->refresh()->fiscal_reference)->toBe('FR-DRAFT-2');
    $this->actingAs(storyUser('employee'))->put("/invoices/{$draft->id}/draft-fiscal", ['fiscal_reference' => 'FR-X'])->assertForbidden();

    $issued = storyIssue($draft->refresh());
    $this->actingAs($this->controller)->put("/invoices/{$issued->id}/draft-fiscal", ['fiscal_reference' => 'FR-OTHER', 'reason' => 'typing error'])->assertSessionHasErrors('invoice');
    // The issued document keeps asking for the password on its own route.
    $this->put("/invoices/{$issued->id}/fiscal-reference", ['fiscal_reference' => 'FR-OTHER', 'reason' => 'typing error'])->assertRedirect(route('password.confirm'));
    // Nor does the editor of a draft reach it.
    $this->put("/invoices/{$issued->id}", ['service_from' => '2026-10-01', 'service_to' => '2026-10-31', 'lines' => [storyLine('1', '100')], 'fiscal_reference' => 'FR-OTHER'])->assertSessionHasErrors();
    expect($issued->refresh()->fiscal_reference)->toBe('FR-DRAFT-2');
});

// S-1703 The preview of the editor shows what is typed, and nothing of it is saved.
it('previews the unsaved changes of a draft and keeps none of them', function () {
    Queue::fake();
    Mail::fake();
    $draft = storyDraft([storyLine('1', '100')]);
    $seen = [];
    View::composer('invoices::invoice', function ($view) use (&$seen): void {
        $seen[] = $view->getData()['i'];
    });
    $rows = fn (): array => [Invoice::query()->sole()->getAttributes(), $draft->lines()->get()->map->getAttributes()->all(), AuditEntry::query()->count(), NumberSequence::query()->count()];
    $before = $rows();

    $response = $this->actingAs($this->controller)->postJson("/invoices/{$draft->id}/draft-preview", [
        'service_from' => '2026-10-01', 'service_to' => '2026-10-31', 'lines' => [storyLine('2', '100', changes: ['description' => 'Changed line'])],
        'intro' => 'New opening', 'discount' => '10', 'po_number' => 'PO-TEST-1', 'fiscal_reference' => 'FR-TEST-1',
    ])->assertOk();

    expect($response->headers->get('Content-Type'))->toBe('application/pdf')
        ->and($response->headers->get('Cache-Control'))->toContain('no-store')
        ->and($response->headers->get('X-Robots-Tag'))->toContain('noindex')
        ->and(str_contains((string) $response->getContent(), '/ca 0.12'))->toBeTrue()
        ->and($seen)->toHaveCount(1)
        ->and($seen[0]['lines'][0]['description'])->toBe('Changed line')
        ->and($seen[0]['net_minor'])->toBe(18000)
        ->and($seen[0]['po_number'])->toBe('PO-TEST-1')
        ->and($rows())->toEqual($before);
    Queue::assertNothingPushed();
    Mail::assertNothingOutgoing();
});

it('previews changes only for who may edit, only for a draft, and refuses what a save would refuse', function () {
    $draft = storyDraft([storyLine('1', '100')]);
    $body = ['service_from' => '2026-10-01', 'service_to' => '2026-10-31', 'lines' => [storyLine('2', '100')]];
    $this->actingAs(storyUser('employee'))->postJson("/invoices/{$draft->id}/draft-preview", $body)->assertForbidden();

    $this->actingAs($this->controller)->postJson("/invoices/{$draft->id}/draft-preview", [...$body, 'lines' => [storyLine('2', '100', changes: ['description' => ''])]])
        ->assertUnprocessable()->assertJsonValidationErrors('lines.0.description');
    // Refused only after the lines were written: they are taken back as well.
    $this->postJson("/invoices/{$draft->id}/draft-preview", [...$body, 'lines' => [storyLine('1', '-50')], 'discount' => '10'])
        ->assertUnprocessable()->assertJsonValidationErrors('discount');
    expect($draft->refresh()->net_minor)->toBe(10000);

    storyIssue($draft);
    $this->postJson("/invoices/{$draft->id}/draft-preview", $body)->assertNotFound();
    expect($draft->refresh()->net_minor)->toBe(10000);
});

// A preview must not hold up the rest of the company: no audit lock, and one of a person at a time.
it('previews without touching the audit chain, one preview of a person at a time (S-1703)', function () {
    $draft = storyDraft([storyLine('1', '100')]);
    $body = ['service_from' => '2026-10-01', 'service_to' => '2026-10-31', 'lines' => [storyLine('2', '100')]];
    $queries = [];
    DB::listen(function ($query) use (&$queries): void {
        $queries[] = $query->sql;
    });

    $this->actingAs($this->controller)->postJson("/invoices/{$draft->id}/draft-preview", $body)->assertOk();
    expect(implode(' ', $queries))->not->toContain('audit_');

    $busy = Cache::lock("invoice-preview:{$this->controller->id}", 30);
    expect($busy->get())->toBeTrue();
    $this->postJson("/invoices/{$draft->id}/draft-preview", $body)->assertTooManyRequests()->assertHeader('Retry-After');
    $busy->release();
    $this->postJson("/invoices/{$draft->id}/draft-preview", $body)->assertOk();
});

// S-1791 The tax case while a client is entered.

it('tells in the client form the tax case a draft invoice then has (S-1791)', function (string $seller, string $vat, string $status, string $country, ?string $vatId, ?string $case, int $tax) {
    $home = $seller === 'BA' ? ['country_code' => 'BA', 'base_currency' => 'BAM'] : ['country_code' => 'DE', 'base_currency' => 'EUR'];
    $this->tenant->update($home);
    storySeller($seller === 'BA' ? ['vat_id' => '123456789012', 'tax_number' => '4200000000000', 'vat_status' => $vat] : ['vat_status' => $vat]);
    $answer = $this->actingAs($this->controller)->postJson('/crm/companies/tax-case', ['tax' => ['tax_status' => $status, 'country_code' => $country, 'vat_id' => $vatId]])->assertOk()->json('tax');
    $draft = storyDraft([storyLine('1', '1000')], storyCompany($status, $country, $vatId, ['currency' => $home['base_currency']]));
    $preview = app(Invoices::class)->preview($draft);

    expect($answer['case'])->toBe($case);
    if ($case === null) {
        expect($preview['totals'])->toBeNull()->and($preview['problems'])->toContain('tax_'.$answer['reason'])
            ->and($answer['text'])->toContain(__("invoices:problem.tax_{$answer['reason']}"));

        return;
    }
    expect(array_values($preview['decisions'])[0]->case->value)->toBe($case)->and($preview['totals']->taxMinor)->toBe($tax)
        ->and($answer['text'])->not->toContain('invoices:')->not->toContain('{')
        ->and(str_contains($answer['text'], $tax === 0 ? 'no tax' : (string) intdiv($tax, 1000).' %'))->toBeTrue();
})->with([
    'DE to DE' => ['DE', 'registered', 'domestic', 'DE', null, 'DE_DOMESTIC_STANDARD', 19000],
    'DE to an AT business' => ['DE', 'registered', 'eu_business', 'AT', 'ATU12345678', 'EU_B2B_REVERSE_CHARGE', 0],
    'DE to an AT business without a number' => ['DE', 'registered', 'eu_business', 'AT', null, null, 0],
    'DE to a private person in AT' => ['DE', 'registered', 'private', 'AT', null, 'EU_B2C_SELLER_COUNTRY', 19000],
    'DE to a business in CH' => ['DE', 'registered', 'non_eu_business', 'CH', null, 'NON_EU_B2B_OUTSIDE_SCOPE', 0],
    'DE to a private person in CH' => ['DE', 'registered', 'private', 'CH', null, null, 0],
    'DE small business' => ['DE', 'small_business', 'domestic', 'DE', null, 'DE_SMALL_BUSINESS', 0],
    'DE domestic status abroad' => ['DE', 'registered', 'domestic', 'AT', null, null, 0],
    'BA to BA' => ['BA', 'registered', 'domestic', 'BA', '123456789012', 'BA_DOMESTIC_STANDARD', 17000],
    'BA to a DE business' => ['BA', 'registered', 'eu_business', 'DE', 'DE123456789', 'BA_EXPORT_SERVICE_B2B', 0],
    'BA to a DE business without a number' => ['BA', 'registered', 'eu_business', 'DE', null, null, 0],
    'BA to a private person in DE' => ['BA', 'registered', 'private', 'DE', null, null, 0],
    'BA outside the VAT system' => ['BA', 'not_registered', 'domestic', 'BA', '123456789012', 'BA_NOT_REGISTERED', 0],
]);

it('shows the tax case only where documents are written, and only to who keeps the tax data (S-1791)', function () {
    $body = ['tax' => ['tax_status' => 'domestic', 'country_code' => 'DE']];
    $this->actingAs(storyUser('project_lead'))->postJson('/crm/companies/tax-case', $body)->assertForbidden();
    $this->actingAs($this->controller)->postJson('/crm/companies/tax-case', ['tax' => ['tax_status' => 'other', 'country_code' => 'XX']])->assertUnprocessable()->assertJsonValidationErrors(['tax.tax_status', 'tax.country_code']);

    app(TenantModules::class)->disable('invoices');
    app()->forgetScopedInstances();
    $this->postJson('/crm/companies/tax-case', $body)->assertOk()->assertExactJson(['tax' => null, 'suggestion' => null]);
});

// S-1800: what the lines typed in the editor add up to is what a save brings, and nothing of it stays.
it('shows the same total while typing as after saving, and stores nothing (S-1800)', function (string $country, array $lines, ?string $discount, int $off, int $net, array $taxes, int $gross) {
    if ($country === 'BA') {
        $this->tenant->update(['country_code' => 'BA', 'base_currency' => 'BAM', 'timezone' => 'Europe/Sarajevo']);
        storySeller(['vat_id' => '123456789012', 'tax_number' => '4200000000000']);
        $this->company = storyCompany('domestic', 'BA', '123456789012', ['currency' => 'BAM']);
    }
    $draft = storyDraft([storyLine('1', '1')]);
    $body = ['service_from' => '2026-10-01', 'service_to' => '2026-10-31', 'lines' => $lines, 'intro' => null, 'closing' => null, 'discount' => $discount];
    $audits = AuditEntry::query()->count();
    $live = $this->actingAs($this->controller)->postJson("/invoices/{$draft->id}/draft-totals", $body)->assertOk()->json();

    expect([$live['discount_minor'], $live['net_minor'], array_column($live['groups'], 'tax_minor'), $live['gross_minor'], $live['undecided']])->toBe([$off, $net, $taxes, $gross, []])
        ->and($live['tax_minor'])->toBe(array_sum($taxes))->and($live['line_nets'])->toHaveCount(count($lines))
        ->and(array_sum($live['line_nets']))->toBe($net + $off)
        ->and($draft->refresh()->net_minor)->toBe(100)->and($draft->lines()->count())->toBe(1)->and(AuditEntry::query()->count())->toBe($audits);

    $this->put("/invoices/{$draft->id}", $body)->assertRedirect()->assertSessionHasNoErrors();
    $saved = app(Invoices::class)->preview($draft->refresh());
    expect([$saved['totals']->groups, $saved['totals']->netMinor, $saved['totals']->grossMinor()])->toEqual([$live['groups'], $net, $gross]);
})->with([
    'two rates' => ['DE', [storyLine('1', '1000'), storyLine('3', '33.33'), storyLine('1', '49.99', 'reduced')], null, 0, 114998, [20900, 350], 136248],
    'with a discount' => ['DE', [storyLine('1', '1000'), storyLine('3', '33.33'), storyLine('1', '49.99', 'reduced')], '10', 11500, 103498, [18810, 315], 122623],
    'tax rounded once' => ['DE', [storyLine('1', '1.50'), storyLine('1', '1.50'), storyLine('1', '1.50')], null, 0, 450, [86], 536],
    'in Bosnia and Herzegovina' => ['BA', [storyLine('1', '1833.33')], null, 0, 183333, [31167], 214500],
]);

it('shows the net and the reason while the tax can not be decided, and refuses what a save refuses (S-1800)', function () {
    $draft = storyDraft([storyLine('2', '50')], storyCompany('eu_business', 'AT', null));
    $body = ['service_from' => '2026-10-01', 'service_to' => '2026-10-31', 'lines' => [storyLine('3', '50')], 'discount' => '10'];
    $url = "/invoices/{$draft->id}/draft-totals";
    $this->actingAs($this->controller)->postJson($url, $body)->assertOk()->assertExactJson([
        'line_nets' => [15000], 'discount_minor' => 1500, 'net_minor' => 13500, 'groups' => [], 'tax_minor' => null, 'gross_minor' => null, 'to_pay_minor' => null, 'undecided' => [__('invoices:problem.tax_vat_id_missing')],
    ]);

    $this->postJson($url, array_replace($body, ['lines' => [storyLine('3', '')]]))->assertUnprocessable();
    // A second question at the same time waits.
    $lock = Cache::lock("invoice-totals:{$this->controller->id}", 30);
    $lock->get();
    $this->postJson($url, $body)->assertStatus(429)->assertHeader('Retry-After', '1');
    $lock->release();

    $this->actingAs(storyUser('employee'))->postJson($url, $body)->assertForbidden();
    $issued = storyIssue(storyDraft([storyLine('1', '1')]));
    $this->actingAs($this->controller)->postJson("/invoices/{$issued->id}/draft-totals", $body)->assertNotFound();
});
