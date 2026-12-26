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
use App\Support\Iban;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Modules\Crm\Domain\Companies;
use Modules\Crm\Domain\Company;
use Modules\Invoices\Domain\EInvoice;
use Modules\Invoices\Domain\EInvoiceRules;
use Modules\Invoices\Domain\Invoice;
use Modules\Invoices\Domain\InvoiceDoc;
use Modules\Invoices\Domain\Invoices;
use Modules\Projects\Domain\Contract;
use Modules\Projects\Domain\Project;
use Modules\Projects\Domain\WorkBreakdown;
use Modules\Rates\Domain\Rates;
use Modules\Timesheets\Domain\TimeEntry;

/*
 * S-1824: an invoice names its contract (BT-12), and what is wrong with an e-invoice is said in words.
 */

beforeEach(function () {
    $this->travelTo('2026-11-05 09:00:00');
    app()->setLocale('en');
    $this->tenant->update(['country_code' => 'DE', 'base_currency' => 'EUR', 'timezone' => 'Europe/Berlin']);
    app(TenantModules::class)->enable('invoices');
    $this->admin = User::factory()->withTwoFactor()->create(['locale' => 'en']);
    app(RoleManager::class)->assign($this->admin, Role::query()->where('key', 'admin')->firstOrFail());
    $this->withSession(['auth.password_confirmed_at' => now()->getTimestamp()])->actingAs($this->admin);
    app(Settings::class)->save('invoices', ['legal_name' => 'Synthetic Seller GmbH', 'street' => 'Teststr. 1', 'postal_code' => '70173', 'city' => 'Stuttgart', 'tax_number' => '99/999/99999', 'vat_id' => 'DE999999999', 'vat_status' => 'registered', 'iban' => 'DE89 3704 0044 0532 0130 00', 'contact_name' => 'Test Contact', 'contact_phone' => '+49 000 0000', 'contact_email' => 'billing@example.test', 'legal_texts_confirmed' => true], $this->admin);
    app()->forgetScopedInstances();
    $this->customer = ruleCustomer('xrechnung_cii');
});

function ruleCustomer(string $format): Company
{
    return app(Companies::class)->create([
        'company' => ['name' => "Customer {$format}", 'kind' => 'customer', 'document_locale' => 'en', 'currency' => 'EUR', 'payment_days' => 14, 'einvoice_format' => $format, 'leitweg_id' => '04011000-1234512345-06'],
        'tax' => ['tax_status' => 'domestic', 'country_code' => 'DE', 'vat_id' => null],
        'address' => ['line1' => 'Weg 2', 'city' => 'Ort', 'postal_code' => '10000', 'country_code' => 'DE'],
        'contacts' => [['last_name' => 'Office', 'email' => 'invoice@example.test', 'invoice_recipient' => true]],
    ], test()->admin);
}

function ruleDraft(?Company $customer = null): Invoice
{
    $line = fn (string $price, string $class): array => ['description' => 'Work', 'quantity' => '2', 'unit' => 'piece', 'unit_price' => $price, 'rate_class' => $class];

    return app(Invoices::class)->draft(($customer ?? test()->customer)->id, '2026-10-01', '2026-10-31', [$line('100', 'standard'), $line('50', 'reduced')], test()->admin)->refresh();
}

/** @return list<string> the codes of the problems of an e-invoice in which a text was replaced */
function ruleCodes(string $xml, string $pattern, string $with): array
{
    $broken = (string) preg_replace($pattern, $with, $xml, 1);
    expect($broken)->not->toBe($xml);

    return array_column(app(EInvoiceRules::class)->problems($broken), 'code');
}

/** A project with approved time of October, two entries of one hour. */
function ruleProject(): Project
{
    $project = Project::query()->create(['number' => 'P-00001', 'name' => 'Rules', 'company_id' => test()->customer->id, 'status' => 'active', 'billing_model' => 'time_and_material', 'currency' => 'EUR']);
    $package = app(WorkBreakdown::class)->add($project, ['name' => 'Consulting', 'billable' => true], null);
    app(Rates::class)->add('tenant', null, '100', 'EUR', '2026-01-01', test()->admin);
    foreach (['2026-10-05', '2026-10-06'] as $day) {
        TimeEntry::query()->create(['user_id' => test()->admin->id, 'project_id' => $project->id, 'work_package_id' => $package->id, 'work_date' => $day, 'duration_minutes' => 60, 'billable_minutes' => 60, 'description' => 'Analysis', 'status' => 'approved']);
    }

    return $project;
}

function ruleContract(Project $project, string $number): Contract
{
    return Contract::query()->create(['project_id' => $project->id, 'number' => $number, 'contract_type' => 'time_and_material', 'status' => 'active', 'rounding_minutes' => 1, 'minimum_minutes' => 0]);
}

it('names the one contract of the time on the draft, the document and the e-invoice', function () {
    $project = ruleProject();
    TimeEntry::query()->where('project_id', $project->id)->update(['contract_id' => ruleContract($project, 'C-2026-004')->id]);

    $draft = app(Invoices::class)->draftFromTime($project->id, '2026-10-01', '2026-10-31', $this->admin);
    expect($draft->contract_number)->toBe('C-2026-004');
    $this->get("/invoices/{$draft->id}")->assertInertia(fn ($p) => $p->where('invoice.contract_number', 'C-2026-004'));

    $issued = app(Invoices::class)->finalizeUnseen($draft, $this->admin)->refresh();
    expect($issued->content()['contract_number'])->toBe('C-2026-004')
        ->and($issued->content()['xml'])->toContain('<ram:ContractReferencedDocument><ram:IssuerAssignedID>C-2026-004</ram:IssuerAssignedID></ram:ContractReferencedDocument>')
        ->and(view('invoices::designs.references', ['i' => ['contract_number' => 'C-2026-004'], 't' => fn (string $k): string => __($k), 'bidi' => fn (string $v): string => $v])->render())->toContain('Contract number: C-2026-004')
        ->and(app(InvoiceDoc::class)->render($issued))->not->toBe('');
    // A correction keeps it.
    expect(app(Invoices::class)->copy($issued, $this->admin)->contract_number)->toBe('C-2026-004');
});

it('fills in no number when the time is for several contracts, and says why', function (bool $second) {
    $project = ruleProject();
    $entries = TimeEntry::query()->where('project_id', $project->id)->orderBy('work_date')->get();
    $entries[0]->forceFill(['contract_id' => ruleContract($project, 'C-1')->id])->saveQuietly();
    if ($second) {
        $entries[1]->forceFill(['contract_id' => ruleContract($project, 'C-2')->id])->saveQuietly();
    }

    $draft = app(Invoices::class)->draftFromTime($project->id, '2026-10-01', '2026-10-31', $this->admin);
    expect($draft->contract_number)->toBeNull()
        ->and(app(Invoices::class)->preview($draft)['warnings'])->toContain('contracts_several');

    $this->put("/invoices/{$draft->id}/references", ['contract_number' => 'C-1'])->assertSessionHasNoErrors()->assertRedirect();
    expect($draft->refresh()->contract_number)->toBe('C-1')
        ->and(app(Invoices::class)->preview($draft)['warnings'])->not->toContain('contracts_several');
})->with(['two contracts' => true, 'part of it on none' => false]);

it('says nothing of contracts when no time is on one', function () {
    $draft = app(Invoices::class)->draftFromTime(ruleProject()->id, '2026-10-01', '2026-10-31', $this->admin);
    expect($draft->contract_number)->toBeNull()->and(app(Invoices::class)->preview($draft)['warnings'])->not->toContain('contracts_several');
});

it('takes a typed number of up to 60 characters over the page and the API', function () {
    $draft = ruleDraft();
    $this->put("/invoices/{$draft->id}/references", ['contract_number' => str_repeat('C', 61)])->assertSessionHasErrors('contract_number');
    $seen = app(Invoices::class)->preview($draft)['seen'];
    $this->put("/invoices/{$draft->id}/references", ['contract_number' => str_repeat('C', 60)])->assertSessionHasNoErrors()->assertRedirect();
    expect($draft->refresh()->contract_number)->toBe(str_repeat('C', 60))
        // What is issued is what was seen, the number too.
        ->and(app(Invoices::class)->preview($draft)['seen'])->not->toBe($seen);

    Sanctum::actingAs($this->admin, ['invoices:read', 'invoices:write']);
    $this->putJson("/api/v1/invoices/{$draft->id}/references", ['contract_number' => 'C-9'])->assertOk()->assertJsonPath('contract_number', 'C-9');
    $this->putJson("/api/v1/invoices/{$draft->id}/references", ['po_number' => 'PO-1'])->assertOk()->assertJsonPath('contract_number', 'C-9');
    $this->putJson("/api/v1/invoices/{$draft->id}/references", ['contract_number' => null])->assertOk()->assertJsonPath('contract_number', null);
});

it('says each problem in words and leads to its field', function () {
    $draft = ruleDraft();
    DB::table('invoice_lines')->where('invoice_id', $draft->id)->orderBy('position')->limit(1)->update(['unit' => 'crate']);
    DB::table('contacts')->where('company_id', $this->customer->id)->update(['email_normalized' => 'not an address']);

    $problems = $this->get("/invoices/{$draft->id}")->inertiaProps('invoice.problems');
    // The official rules only warn of the address, so it stops nothing here either.
    expect($problems)->toBe([['text' => __('invoices:einvoice.unit', ['line' => '1']), 'field' => 'draft.lines', 'edit' => true, 'url' => null]])
        ->and($this->get("/invoices/{$draft->id}")->inertiaProps('invoice.warnings'))->toContain(__('invoices:einvoice.buyer_address'));

    Sanctum::actingAs($this->admin, ['invoices:read', 'invoices:write']);
    $this->getJson("/api/v1/invoices/{$draft->id}/preview")->assertOk()->assertJsonPath('problems', [])
        ->assertJsonPath('problem_details.0.code', 'BR-CL-23')->assertJsonPath('problem_details.0.field', 'draft.lines')->assertJsonPath('problem_details.0.stops', true)
        ->assertJsonPath('problem_details.1.field', 'buyer.email')->assertJsonPath('problem_details.1.stops', false);

    expect(fn () => app(Invoices::class)->finalizeUnseen($draft, $this->admin))->toThrow(ValidationException::class, __('invoices:einvoice.unit', ['line' => '1']));
    expect($draft->refresh()->status)->toBe('draft');
});

it('issues what the official rules only warn of', function () {
    app(Settings::class)->save('invoices', ['contact_phone' => '-'], $this->admin, only: true);
    DB::table('contacts')->where('company_id', $this->customer->id)->update(['email_normalized' => 'office@intranet']);
    app()->forgetScopedInstances();
    $draft = ruleDraft();
    expect($this->get("/invoices/{$draft->id}")->inertiaProps('invoice.warnings'))->toContain(__('invoices:einvoice.seller_phone'), __('invoices:einvoice.buyer_address'))
        ->and(app(Invoices::class)->finalizeUnseen($draft, $this->admin)->refresh()->status)->toBe('finalized');
});

it('gives what is outside the tax a rate of zero in the group of an XRechnung, as it demands one there', function (string $format, string $group, string $line) {
    $customer = app(Companies::class)->create([
        'company' => ['name' => 'Abroad', 'kind' => 'customer', 'document_locale' => 'en', 'currency' => 'EUR', 'payment_days' => 14, 'einvoice_format' => $format, 'leitweg_id' => '04011000-1234512345-06'],
        'tax' => ['tax_status' => 'non_eu_business', 'country_code' => 'CH', 'vat_id' => null],
        'address' => ['line1' => 'Weg 2', 'city' => 'Ort', 'postal_code' => '8000', 'country_code' => 'CH'],
        'contacts' => [['last_name' => 'Office', 'email' => 'invoice@example.test', 'invoice_recipient' => true]],
    ], $this->admin);
    $xml = app(Invoices::class)->finalizeUnseen(ruleDraft($customer), $this->admin)->refresh()->content()['xml'];
    $x = new DOMXPath(tap(new DOMDocument, fn (DOMDocument $d) => $d->loadXML($xml)));
    expect($x->query($group)->length)->toBe($format === 'zugferd' ? 0 : 1)->and($x->query($line)->length)->toBe(0)
        ->and(app(EInvoiceRules::class)->problems($xml))->toBe([]);
    if ($format !== 'zugferd') {
        expect((float) $x->query($group)->item(0)->nodeValue)->toBe(0.0);
    }
})->with([
    ['zugferd', '//*[local-name()="ApplicableHeaderTradeSettlement"]/*[local-name()="ApplicableTradeTax"]/*[local-name()="RateApplicablePercent"]', '//*[local-name()="SpecifiedLineTradeSettlement"]//*[local-name()="RateApplicablePercent"]'],
    ['xrechnung_cii', '//*[local-name()="ApplicableHeaderTradeSettlement"]/*[local-name()="ApplicableTradeTax"]/*[local-name()="RateApplicablePercent"]', '//*[local-name()="SpecifiedLineTradeSettlement"]//*[local-name()="RateApplicablePercent"]'],
    ['xrechnung_ubl', '//*[local-name()="TaxSubtotal"]/*[local-name()="TaxCategory"]/*[local-name()="Percent"]', '//*[local-name()="ClassifiedTaxCategory"]/*[local-name()="Percent"]'],
]);

it('shows a draft whose language lacks a legal text instead of failing', function () {
    $draft = ruleDraft();
    DB::table('company_tax_profiles')->where('company_id', $this->customer->id)->update(['tax_status' => 'non_eu_business', 'country_code' => 'CH']);
    DB::table('companies')->where('id', $this->customer->id)->update(['document_locale' => 'zz']);
    $draft->update(['locale' => 'zz']);
    app()->forgetScopedInstances();
    expect(array_column($this->get("/invoices/{$draft->id}")->assertOk()->inertiaProps('invoice.problems'), 'text'))->toContain(__('invoices:problem.language'));
});

it('leads to the settings only who may change them', function () {
    $draft = ruleDraft();
    DB::table('settings')->where('key', 'invoices.contact_name')->delete();
    app()->forgetScopedInstances();
    $url = fn (): mixed => $this->get("/invoices/{$draft->id}")->inertiaProps('invoice.problems.0.url');
    expect($url())->toBe('/admin/settings#settings-invoices');

    $controller = User::factory()->withTwoFactor()->create(['locale' => 'en']);
    app(RoleManager::class)->assign($controller, Role::query()->where('key', 'controller')->firstOrFail());
    $this->actingAs($controller);
    expect($url())->toBeNull();
});

it('finds nothing wrong with what it writes, in every form', function (string $format) {
    $draft = ruleDraft(ruleCustomer($format));
    expect(app(Invoices::class)->problems($draft, app(Invoices::class)->preview($draft)))->toBe([]);
    $issued = app(Invoices::class)->finalizeUnseen($draft, $this->admin)->refresh();
    expect(app(EInvoiceRules::class)->problems($issued->content()['xml']))->toBe([]);
    $note = app(Invoices::class)->credit($issued, [1 => 1000], 'Discount', $this->admin)->refresh();
    expect(app(EInvoiceRules::class)->problems($note->content()['xml']))->toBe([]);
})->with(['zugferd', 'xrechnung_cii', 'xrechnung_ubl']);

it('knows each rule by its code', function (string $pattern, string $with, string $code) {
    $xml = app(Invoices::class)->finalizeUnseen(ruleDraft(), $this->admin)->refresh()->content()['xml'];
    expect(ruleCodes($xml, $pattern, $with))->toContain($code);
})->with([
    'sum of the lines' => ['#(<ram:LineTotalAmount>)300.00#', '${1}301.00', 'BR-CO-10'],
    'net' => ['#(<ram:TaxBasisTotalAmount>)300.00#', '${1}299.99', 'BR-CO-13'],
    'sum of the taxes' => ['#(<ram:TaxTotalAmount[^>]*>)45.00#', '${1}45.01', 'BR-CO-14'],
    'gross' => ['#(<ram:GrandTotalAmount>)345.00#', '${1}345.01', 'BR-CO-15'],
    'to pay' => ['#(<ram:DuePayableAmount>)345.00#', '${1}344.00', 'BR-CO-16'],
    'tax of a group' => ['#(<ram:CalculatedAmount>)38.00#', '${1}39.50', 'BR-CO-17'],
    'lines without their group' => ['#(<ram:SpecifiedLineTradeSettlement>.*?<ram:RateApplicablePercent>)19[.0]*#s', '${1}16.00', 'BR-S-08'],
    'net of a group' => ['#(<ram:BasisAmount>)200.00#', '${1}202.00', 'BR-S-08'],
    'full rate of zero' => ['#(<ram:RateApplicablePercent>)19[.0]*#', '${1}0', 'BR-S-05'],
    'free without a reason' => ['#<ram:CategoryCode>S(</ram:CategoryCode>(?!.*<ram:CategoryCode>))#s', '<ram:CategoryCode>AE${1}', 'BR-AE-10'],
    'unit' => ['#unitCode="C62"#', 'unitCode="XXX"', 'BR-CL-23'],
    'own address' => ['#<ram:URIID schemeID="EM">billing@example.test#', '<ram:URIID schemeID="EM">billing', 'BR-DE-28'],
    'telephone' => ['#\+49 000 0000#', 'none 12', 'BR-DE-27'],
    'IBAN' => ['#DE89370400440532013000#', 'DE88370400440532013000', 'BR-DE-19'],
]);

it('accepts the example accounts', fn () => expect(Iban::valid('DE89 3704 0044 0532 0130 00'))->toBeTrue()->and(Iban::valid('DE88 3704 0044 0532 0130 00'))->toBeFalse());

it('takes back an invoice that was issued before the rules', function () {
    $issued = app(Invoices::class)->finalizeUnseen(ruleDraft(), $this->admin)->refresh();
    $content = [...$issued->content(), 'kind' => 'cancellation'];
    $content['lines'][0]['unit'] = 'crate';
    expect(app(EInvoice::class)->problems($content))->toBe([]);
});
