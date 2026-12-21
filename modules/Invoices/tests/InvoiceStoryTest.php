<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Api\ApiTokens;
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
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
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
    app(Settings::class)->save('invoices', array_replace(['legal_name' => 'Synthetic Seller GmbH', 'street' => 'Teststr. 1', 'postal_code' => '70173', 'city' => 'Stuttgart', 'tax_number' => '99/999/99999', 'vat_id' => 'DE999999999', 'vat_status' => 'registered', 'bank' => 'Test Bank', 'iban' => 'DE00 0000', 'bic' => 'TESTDEXX', 'contact' => 'billing@example.test', 'contact_name' => 'Test Contact', 'contact_phone' => '+49 000 0000', 'contact_email' => 'billing@example.test', 'legal_texts_confirmed' => true], $changes), storyUser('admin'));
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

function storyIssue(Invoice $invoice): Invoice
{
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
        // Germany keeps its own wording only: in German both notices read the same.
        ->and($notices('eu_business', 'DE', 'DE123456789'))->toBe(['invoices:legal_notice.ba_export_service', 'invoices:legal_notice.reverse_charge_de'])
        // An exempt business is liable as well.
        ->and($notices('exempt', 'DE', 'DE123456789'))->toBe(['invoices:legal_notice.ba_export_service', 'invoices:legal_notice.reverse_charge_de'])
        ->and($notices('non_eu_business', 'RS', null))->toBe(['invoices:legal_notice.ba_export_service']);
});

// S-0960 Mandatory fields per pack (customer address and service period; seller tax data is in InvoiceTest).
it('blocks issuing without customer address or service period and says so on the draft', function () {
    $invoice = storyDraft([storyLine('1', '100')]);
    Address::query()->where('owner_type', 'company')->where('owner_id', $this->company->id)->delete();

    expect(app(Invoices::class)->preview($invoice)['problems'])->toContain('customer_address');
    expect($this->actingAs($this->controller)->get("/invoices/{$invoice->id}")->inertiaProps('invoice.problems'))->toContain('The customer has no billing address.');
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
        ->toContain('Test Bank DE00 0000 TESTDEXX');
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
        ->and($refused?->errors()['invoice'][0])->toBe(__('invoices:errors.einvoice', [], 'bs'))->not->toBe(__('invoices:errors.einvoice', [], 'en'));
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
        $text('ba_not_registered', 'bs'), $text('ba_export_service', 'bs'),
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

it('asks for the password again before the combined save changes the fiscal receipt number, as its own route does', function () {
    $draft = storyDraft([storyLine('1', '100')]);
    $data = ['service_from' => '2026-10-01', 'service_to' => '2026-10-31', 'lines' => [storyLine('1', '100')]];
    $url = "/invoices/{$draft->id}";
    $this->actingAs($this->controller)->put($url, [...$data, 'fiscal_reference' => 'FR-TEST-1'])->assertSessionHasNoErrors();

    $this->withSession(['auth.password_confirmed_at' => 0]);
    $this->put($url, [...$data, 'fiscal_reference' => 'FR-TEST-2'])->assertSessionHasErrors('fiscal_reference');
    $this->put($url, [...$data, 'fiscal_reference' => ''])->assertSessionHasErrors('fiscal_reference');
    expect($draft->refresh()->fiscal_reference)->toBe('FR-TEST-1');

    // Unchanged or left out, the rest of the draft still saves.
    $this->put($url, [...$data, 'fiscal_reference' => 'FR-TEST-1'])->assertSessionHasNoErrors();
    $this->put($url, $data)->assertSessionHasNoErrors();
    expect($draft->refresh()->fiscal_reference)->toBe('FR-TEST-1')
        ->and(AuditEntry::query()->where('action', 'invoices.fiscal_reference')->count())->toBe(1);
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

// S-1706 The totals of a BAM invoice of a seller in Bosnia and Herzegovina, also in EUR for information.
function storyBosnia(string $status = 'domestic', string $country = 'BA', ?string $vatId = '200000000000', array $company = []): Company
{
    app(TenantContext::class)->current()->update(['country_code' => 'BA', 'base_currency' => 'BAM']);
    storySeller(['vat_id' => '123456789012', 'tax_number' => null, 'city' => 'Primjergrad']);

    return storyCompany($status, $country, $vatId, ['currency' => 'BAM', ...$company]);
}

function storyInEuro(Invoice $draft): Invoice
{
    app(Invoices::class)->setSecondCurrency($draft, 'EUR', test()->controller);

    return $draft->refresh();
}

/** The text of the Word copy of an invoice. */
function storyDocxText(Invoice $invoice): string
{
    $file = (string) tempnam(sys_get_temp_dir(), 'docx');
    file_put_contents($file, app(InvoiceDoc::class)->render($invoice));
    $zip = new ZipArchive;
    $zip->open($file);
    $xml = (string) $zip->getFromName('word/document.xml');
    $zip->close();
    unlink($file);

    return html_entity_decode((string) preg_replace('/\s+/', ' ', strip_tags($xml)));
}

/** @return array{currency: string, rate: string, net_minor: int, tax_minor: int, gross_minor: int} */
function storyEuro(int $net, int $tax, int $gross): array
{
    return ['currency' => 'EUR', 'rate' => '1.95583', 'net_minor' => $net, 'tax_minor' => $tax, 'gross_minor' => $gross];
}

it('shows gross and tax in EUR, each rounded once, and the net as gross less tax', function (string $price, string $status, string $country, ?string $vatId, array $euro) {
    $invoice = storyIssue(storyInEuro(storyDraft([storyLine('1', $price)], storyBosnia($status, $country, $vatId))));
    $content = $invoice->content();

    expect($content['second_currency'])->toEqual(storyEuro(...$euro))
        // The legal amounts stay in BAM.
        ->and($content['currency'])->toBe('BAM')->and($content['gross_minor'])->toBe($invoice->gross_minor);
})->with([
    'tax of 17 %' => ['1000', 'domestic', 'BA', '200000000000', [51129, 8692, 59821]],
    'net is not converted on its own' => ['20', 'domestic', 'BA', '200000000000', [1022, 174, 1196]],
    'a large amount without tax' => ['1000000', 'eu_business', 'DE', 'DE123456789', [51129188, 0, 51129188]],
]);

it('prints the EUR amounts as information, with the rate once, on the draft, the PDF and the Word copy', function () {
    $draft = storyInEuro(storyDraft([storyLine('1', '20')], storyBosnia()));
    $pdf = app(Invoices::class)->draftContent($draft);
    expect($pdf['second_currency'])->toEqual(storyEuro(1022, 174, 1196));

    $invoice = storyIssue($draft);
    [$html] = storyDocument($invoice);
    foreach ([html_entity_decode(strip_tags($html)), storyDocxText($invoice)] as $text) {
        expect($text)->toContain('For information only, in EUR')->toContain('10.22')->toContain('1.74')->toContain('11.96')
            ->toContain('The amounts in BAM are binding')->and(substr_count($text, '1.95583'))->toBe(1);
    }
});

it('leaves a document without a second currency as it was', function () {
    $invoice = storyIssue(storyDraft([storyLine('1', '20')], storyBosnia()));

    expect($invoice->content())->not->toHaveKey('second_currency')
        ->and(storyDocxText($invoice))->not->toContain('For information only');
});

it('computes the EUR amounts of a cancellation and a credit note from their own amounts', function () {
    $customer = storyBosnia();
    $issued = fn (): Invoice => storyIssue(storyInEuro(storyDraft([storyLine('1', '1000')], $customer)));

    $cancellation = app(Invoices::class)->cancel($issued(), $this->controller);
    expect($cancellation->content()['second_currency'])->toEqual(storyEuro(-51129, -8692, -59821));

    $note = app(Invoices::class)->credit($issued(), [1 => 10000], 'Synthetic reason', $this->controller);
    expect($note->content()['second_currency'])->toEqual(storyEuro(-5113, -869, -5982));

    $takenBack = app(Invoices::class)->cancel($note, $this->controller, 'Synthetic reason');
    expect($takenBack->content()['second_currency'])->toEqual(storyEuro(5113, 869, 5982));
});

it('keeps the e-invoice in BAM and names the EUR amounts in a note', function () {
    $customer = storyBosnia('eu_business', 'DE', 'DE123456789', ['einvoice_format' => 'zugferd']);
    $invoice = storyIssue(storyInEuro(storyDraft([storyLine('1', '20')], $customer)));
    $xml = $invoice->content()['xml'];
    expect($xml)->toContain('For information only, in EUR')->toContain('10.23 EUR')
        ->toContain('<ram:InvoiceCurrencyCode>BAM</ram:InvoiceCurrencyCode>')->not->toContain('TaxCurrencyCode');

    // Stated positive like every amount of a credit note in the XML.
    $credit = app(Invoices::class)->credit($invoice->refresh(), [1 => 2000], 'Synthetic reason', $this->controller)->content()['xml'];
    expect($credit)->toContain('10.23 EUR')->not->toContain('-10.23');
});

it('offers EUR only on a BAM draft of a seller in Bosnia and Herzegovina', function () {
    $set = fn (Invoice $invoice, ?string $currency = 'EUR') => fn () => app(Invoices::class)->setSecondCurrency($invoice, $currency, $this->controller);
    // A seller in Germany.
    expect($set(storyDraft([storyLine('1', '1')])))->toThrow(ValidationException::class);

    $customer = storyBosnia();
    expect($set(storyDraft([storyLine('1', '1')], storyCompany('domestic', 'BA', '200000000000'))))->toThrow(ValidationException::class)
        ->and($set(storyDraft([storyLine('1', '1')], $customer), 'USD'))->toThrow(ValidationException::class)
        ->and($set(storyIssue(storyDraft([storyLine('1', '1')], $customer))))->toThrow(ValidationException::class);

    $draft = storyInEuro(storyDraft([storyLine('1', '1')], $customer));
    $set($draft, null)();
    expect($draft->refresh()->second_currency)->toBeNull();
});

it('keeps the choice on a copy and a correction and drops it with another currency', function () {
    $customer = storyBosnia();
    $invoice = storyIssue(storyInEuro(storyDraft([storyLine('1', '20')], $customer)));

    expect(app(Invoices::class)->copy($invoice, $this->controller)->second_currency)->toBe('EUR');
    $corrected = app(Invoices::class)->correct($invoice, $this->controller);
    expect($corrected->second_currency)->toBe('EUR');

    app(Invoices::class)->changeCurrency($corrected, 'EUR', $this->controller);
    expect($corrected->refresh()->second_currency)->toBeNull();
});

it('warns when the prices were agreed in EUR and only converted to BAM', function () {
    $customer = storyBosnia();
    $draft = storyDraft([storyLine('1', '1')], storyCompany('domestic', 'BA', '200000000000'));
    app(Invoices::class)->changeCurrency($draft, 'BAM', $this->controller);

    expect(app(Invoices::class)->preview(storyInEuro($draft))['warnings'])->toContain('second_currency_converted')
        ->and(app(Invoices::class)->preview(storyInEuro(storyDraft([storyLine('1', '1')], $customer)))['warnings'])->not->toContain('second_currency_converted');
});

it('lets only who drafts invoices choose the second currency and records it', function () {
    $draft = storyDraft([storyLine('1', '20')], storyBosnia());
    $seen = app(Invoices::class)->preview($draft)['seen'];

    $this->actingAs(storyUser('employee'))->put("/invoices/{$draft->id}/second-currency", ['second_currency' => 'EUR'])->assertForbidden();
    $this->actingAs($this->controller)->put("/invoices/{$draft->id}/second-currency", ['second_currency' => 'EUR'])->assertSessionHasNoErrors();

    expect($draft->refresh()->second_currency)->toBe('EUR')
        ->and(app(Invoices::class)->preview($draft)['seen'])->not->toBe($seen)
        ->and(AuditEntry::query()->where('action', 'invoices.second_currency_changed')->sole()->contextData())->toMatchArray(['to' => 'EUR']);

    app(TenantContext::class)->run(Tenant::factory()->create(), function () use ($draft) {
        expect(fn () => app(Invoices::class)->setSecondCurrency($draft, null, $this->controller))->toThrow(ModelNotFoundException::class);
    });
    expect($draft->refresh()->second_currency)->toBe('EUR');
});

/** A draft made in EUR, converted to BAM, with its totals also in EUR. */
function storyConverted(string $format = 'pdf'): Invoice
{
    $draft = storyDraft([storyLine('1', '1000')], storyBosnia('eu_business', 'DE', 'DE123456789', ['currency' => 'EUR', 'einvoice_format' => $format]));
    app(Invoices::class)->changeCurrency($draft, 'BAM', test()->controller);

    return storyInEuro($draft);
}

it('names the rate once also in the e-invoice of a converted draft', function () {
    $xml = storyIssue(storyConverted('zugferd'))->content()['xml'];

    expect(substr_count($xml, '1.95583'))->toBe(1);
});

it('names the rate once on the PDF and the Word copy of a converted draft', function () {
    $invoice = storyIssue(storyConverted());
    [$html] = storyDocument($invoice);

    expect(substr_count(html_entity_decode(strip_tags($html)), '1.95583'))->toBe(1)
        ->and(substr_count(storyDocxText($invoice), '1.95583'))->toBe(1);
});

it('still warns on a copy and a correction of a converted invoice', function () {
    $invoice = storyIssue(storyConverted());
    $warnings = fn (Invoice $draft): array => app(Invoices::class)->preview($draft)['warnings'];

    expect($warnings(app(Invoices::class)->copy($invoice, $this->controller)))->toContain('second_currency_converted')
        ->and($warnings(app(Invoices::class)->correct($invoice, $this->controller)))->toContain('second_currency_converted');
});

it('chooses the second currency over the API', function () {
    app(RoleManager::class)->grant(Role::query()->where('key', 'controller')->firstOrFail(), ['core.api_tokens.manage']);
    $draft = storyDraft([storyLine('1', '20')], storyBosnia());
    $token = app(ApiTokens::class)->create(storyUser('controller'), 't', ['invoices:write'], 30)['secret'];
    app('auth')->forgetGuards();
    $set = fn (?string $currency) => $this->withToken($token)->putJson("/api/v1/invoices/{$draft->id}/second-currency", ['second_currency' => $currency]);

    $set('EUR')->assertOk()->assertJsonPath('second_currency', 'EUR');
    $set('USD')->assertStatus(422);
    $set(null)->assertOk()->assertJsonPath('second_currency', null);
});
