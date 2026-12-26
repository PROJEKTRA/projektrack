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
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\View;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia;
use Laravel\Sanctum\Sanctum;
use Modules\Crm\Domain\Companies;
use Modules\Crm\Domain\Company;
use Modules\Invoices\Domain\Drafts;
use Modules\Invoices\Domain\EInvoice;
use Modules\Invoices\Domain\Invoice;
use Modules\Invoices\Domain\InvoiceDoc;
use Modules\Invoices\Domain\InvoiceLine;
use Modules\Invoices\Domain\InvoicePdf;
use Modules\Invoices\Domain\Invoices;
use Modules\Invoices\Domain\Ledger;
use Modules\Projects\Domain\Contract;
use Modules\Projects\Domain\Project;

/*
 * S-1823: a down payment is an invoice of its own, and the final invoice takes it off once. Offered only to
 * sellers whose rules are settled: Bosnia and Herzegovina outside the VAT system.
 */

beforeEach(function () {
    $this->travelTo('2026-07-05 09:00:00');
    app()->setLocale('en');
    app(TenantModules::class)->enable('invoices');
    $this->admin = User::factory()->withTwoFactor()->create(['locale' => 'en']);
    app(RoleManager::class)->assign($this->admin, Role::query()->where('key', 'admin')->firstOrFail());
    $this->withSession(['auth.password_confirmed_at' => now()->getTimestamp()])->actingAs($this->admin);
    downSeller('not_registered');
    $this->customer = downCustomer();
});

function downSeller(string $status, string $country = 'BA'): void
{
    [$currency, $zone] = $country === 'DE' ? ['EUR', 'Europe/Berlin'] : ['BAM', 'Europe/Sarajevo'];
    app(TenantContext::class)->current()->update(['country_code' => $country, 'base_currency' => $currency, 'timezone' => $zone]);
    app(Settings::class)->save('invoices', ['legal_name' => 'Synthetic Seller', 'street' => 'Teststr. 1', 'postal_code' => '70000', 'city' => 'Ort', 'tax_number' => '4200000000000', 'vat_id' => ['DE' => 'DE999999999'][$country] ?? ($status === 'registered' ? '200000000000' : null), 'vat_status' => $status, 'contact_name' => 'Test Contact', 'contact_phone' => '+387 000 000', 'contact_email' => 'billing@example.test', 'iban' => 'BA39 1290 0794 0102 8494', 'legal_texts_confirmed' => true], test()->admin);
    app()->forgetScopedInstances();
}

/** @param array<string, mixed> $with */
function downCustomer(array $with = [], string $currency = 'BAM', string $country = 'BA'): Company
{
    return app(Companies::class)->create([
        'company' => ['name' => 'Customer', 'kind' => 'customer', 'document_locale' => 'en', 'currency' => $currency, 'payment_days' => 14, 'einvoice_format' => 'pdf', ...$with],
        'tax' => ['tax_status' => $country === 'BA' ? 'domestic' : 'eu_business', 'country_code' => $country, 'vat_id' => $country === 'BA' ? null : 'DE123456789', 'tax_number' => $country === 'BA' ? '4200000000001' : null],
        'address' => ['line1' => 'Weg 2', 'city' => 'Ort', 'postal_code' => '71000', 'country_code' => $country],
        'contacts' => [['last_name' => 'Office', 'email' => 'invoice@example.test', 'invoice_recipient' => true]],
    ], test()->admin);
}

function downService(): Invoices
{
    return app(Invoices::class);
}

/** An issued down payment of a net amount in minor units, paid in full unless told otherwise. */
function downIssued(int $net, bool $paid = true, ?Company $customer = null, ?string $class = 'standard'): Invoice
{
    $customer ??= test()->customer;
    $draft = downService()->downPayment($customer->id, null, $customer->currency, [$class => $net], null, $net, '', test()->admin);
    $draft->update(['fiscal_reference' => 'BF-'.$net]);
    $issued = downService()->finalizeUnseen($draft, test()->admin)->refresh();
    if ($paid) {
        downService()->pay($issued, now()->toDateString(), $issued->gross_minor, null, test()->admin);
    }

    return $issued->refresh();
}

/** A draft over the whole supply. */
function downFinal(string $net = '10000', ?Company $customer = null): Invoice
{
    $draft = downService()->draft(($customer ?? test()->customer)->id, '2026-07-01', '2026-07-05', [['description' => 'Work', 'quantity' => '1', 'unit' => 'piece', 'unit_price' => $net, 'rate_class' => 'standard']], test()->admin);
    $draft->update(['fiscal_reference' => 'BF-F']);

    return $draft->refresh();
}

/** The page the PDF is made of. */
function downHtml(Invoice $invoice): string
{
    $html = '';
    View::composer('invoices::invoice', function ($view) use (&$html): void {
        if ($html === '') {
            $html = '-';
            $html = $view->render();
        }
    });
    app(InvoicePdf::class)->render($invoice);

    return $html;
}

/** @return list<string> */
function downProblems(Invoice $draft): array
{
    return downService()->preview($draft->refresh())['problems'];
}

/** @param Closure(): mixed $do */
function downRefused(Closure $do, string $words): void
{
    try {
        $do();
    } catch (ValidationException $e) {
        expect(implode(' ', array_merge(...array_values($e->errors()))))->toContain($words);

        return;
    }
    throw new RuntimeException('Nothing was refused.');
}

it('writes a down payment as a percent of a sum or as an amount', function () {
    $draft = downService()->downPayment($this->customer->id, null, 'BAM', ['standard' => 1_000_000], 300_000, null, 'Contract C-7', $this->admin);
    expect($draft->advance)->toBeTrue()
        ->and($draft->net_minor)->toBe(300_000)
        ->and($draft->lines()->sole()->description)->toMatch('/^Down payment of 30 % on BAM\s10,000\.00: Contract C-7\z/u');

    $amount = downService()->downPayment($this->customer->id, null, 'BAM', ['standard' => 1], null, 123_456, '', $this->admin);
    expect($amount->net_minor)->toBe(123_456)->and($amount->lines()->sole()->description)->toBe('Down payment');
});

it('splits a percent over the tax classes to the cent', function () {
    $draft = downService()->downPayment($this->customer->id, null, 'BAM', ['standard' => 3_333, 'reduced' => 6_667], 333_300, null, '', $this->admin);
    expect($draft->net_minor)->toBe(3_333)
        ->and($draft->lines()->get()->pluck('net_minor', 'rate_class')->all())->toEqual(['standard' => 1_111, 'reduced' => 2_222]);
});

it('refuses an amount of nothing, more than all, or below zero', function (?int $ppm, ?int $amount) {
    downRefused(fn () => downService()->downPayment($this->customer->id, null, 'BAM', ['standard' => 1_000_000], $ppm, $amount, '', $this->admin), 'greater than zero');
})->with([[0, null], [1_000_001, null], [null, 0], [null, -5]]);

it('issues it on the day it is asked for, in the numbers of invoices, under its own title', function () {
    $draft = downService()->downPayment($this->customer->id, null, 'BAM', ['standard' => 300_000], null, 300_000, '', $this->admin);
    $draft->update(['fiscal_reference' => 'BF-1']);
    $this->travelTo('2026-07-09 09:00:00');
    $issued = downService()->finalizeUnseen($draft->refresh(), $this->admin)->refresh();
    $next = downService()->finalizeUnseen(downFinal(), $this->admin)->refresh();

    expect($issued->kind)->toBe('invoice')
        ->and($issued->service_to->toDateString())->toBe('2026-07-09')
        ->and($issued->content()['advance'])->toBeTrue()
        ->and($issued->tax_minor)->toBe(0)
        ->and((int) substr((string) $next->number, -4))->toBe((int) substr((string) $issued->number, -4) + 1);
    $html = downHtml($issued);
    expect($html)->toContain('Down payment invoice')->not->toContain('Service period');
});

it('takes a paid down payment off the final invoice and asks for the rest', function () {
    $advance = downIssued(300_000);
    $final = downFinal();
    downService()->takeOff($final, [$advance->id], $this->admin);
    expect($final->refresh()->net_minor)->toBe(700_000)->and(downProblems($final))->toBe([]);

    $issued = downService()->finalizeUnseen($final, $this->admin)->refresh();
    $content = $issued->content();
    expect($issued->gross_minor)->toBe(700_000)
        ->and($issued->openMinor())->toBe(700_000)
        ->and($content['before_advances']['gross_minor'])->toBe(1_000_000)
        ->and($content['advances'])->toHaveCount(1)
        ->and($content['advances'][0])->toMatchArray(['number' => $advance->number, 'date' => '2026-07-05', 'gross_minor' => 300_000]);

    $html = downHtml($issued);
    $text = html_entity_decode(strip_tags($html));
    expect($text)->toContain('10,000.00')->toContain((string) $advance->number)->toContain('3,000.00')->toContain('7,000.00');
    expect(app(InvoiceDoc::class)->render($issued))->not->toBe('');
});

it('takes each down payment off once', function () {
    $one = downIssued(300_000);
    $two = downIssued(200_000);
    $final = downFinal();
    downService()->takeOff($final, [$one->id, $two->id], $this->admin);
    expect($final->refresh()->net_minor)->toBe(500_000);

    downRefused(fn () => downService()->takeOff(downFinal(), [$one->id], $this->admin), 'cannot be taken off');
    // Left out again, it is free for another invoice.
    downService()->takeOff($final->refresh(), [$two->id], $this->admin);
    expect($final->refresh()->net_minor)->toBe(800_000)->and($one->refresh()->taken_off_by_id)->toBeNull();
    downService()->takeOff($other = downFinal(), [$one->id], $this->admin);
    expect($one->refresh()->taken_off_by_id)->toBe($other->id);
});

it('offers only issued down payments of the same customer and currency', function () {
    $foreign = downCustomer(['name' => 'Another']);
    $euro = downCustomer(['name' => 'Euro'], 'EUR');
    $draft = downService()->downPayment($this->customer->id, null, 'BAM', ['standard' => 5], null, 5, '', $this->admin);
    $plain = downService()->finalizeUnseen(downFinal(), $this->admin);
    $final = downFinal();
    foreach ([downIssued(100, true, $foreign), downIssued(100, true, $euro), $draft, $plain] as $wrong) {
        downRefused(fn () => downService()->takeOff($final, [$wrong->id], $this->admin), 'cannot be taken off');
    }
    // A down payment takes no other one off.
    downRefused(fn () => downService()->takeOff($draft->refresh(), [downIssued(300)->id], $this->admin), 'cannot be taken off');
});

it('is not issued while a down payment is not paid, or only in part', function () {
    $advance = downIssued(300_000, false);
    $final = downFinal();
    downService()->takeOff($final, [$advance->id], $this->admin);
    expect(downProblems($final))->toBe(['advance_unpaid']);
    downService()->pay($advance, '2026-07-05', 100_000, null, $this->admin);
    expect(downProblems($final))->toBe(['advance_unpaid']);

    // The rest was given back with a credit note: only what was paid is taken off.
    downService()->credit($advance->refresh(), [1 => 200_000], 'Less agreed', $this->admin);
    expect(downProblems($final))->toBe([])->and($final->refresh()->net_minor)->toBe(900_000);
});

it('is not issued when more was paid before than it asks for', function () {
    $advance = downIssued(300_000);
    $final = downFinal('2000');
    downService()->takeOff($final, [$advance->id], $this->admin);
    expect(downProblems($final))->toBe(['advance_exceeds']);
});

it('says when the customer has a down payment that is not taken off', function () {
    $final = downFinal();
    expect(downService()->preview($final)['warnings'])->not->toContain('advance_left');
    $advance = downIssued(300_000);
    expect(downService()->preview($final)['warnings'])->toContain('advance_left');
    downService()->takeOff($final, [$advance->id], $this->admin);
    expect(downService()->preview($final->refresh())['warnings'])->not->toContain('advance_left');
});

it('keeps a down payment as it is while an issued invoice took it off', function () {
    $advance = downIssued(300_000);
    $final = downFinal();
    downService()->takeOff($final, [$advance->id], $this->admin);
    $final = downService()->finalizeUnseen($final->refresh(), $this->admin)->refresh();
    $advance->refresh();
    foreach ([
        fn () => downService()->cancel($advance, $this->admin),
        fn () => downService()->correct($advance, $this->admin),
        fn () => downService()->credit($advance, [1 => 100], 'x', $this->admin),
        fn () => downService()->pay($advance, '2026-07-05', -100, null, $this->admin),
    ] as $do) {
        downRefused($do, (string) $final->number);
    }

    // After the final invoice is cancelled it can be taken off again.
    $cancellation = downService()->cancel($final, $this->admin)->refresh();
    expect($advance->refresh()->taken_off_by_id)->toBeNull()
        ->and($cancellation->gross_minor)->toBe(-700_000)
        ->and($cancellation->content()['before_advances']['gross_minor'])->toBe(-1_000_000)
        ->and($cancellation->content()['advances'][0]['gross_minor'])->toBe(-300_000);
    downHtml($cancellation);
    downService()->takeOff($again = downFinal(), [$advance->id], $this->admin);
    expect($again->refresh()->net_minor)->toBe(700_000);
});

it('releases what a draft holds when the draft is thrown away or the down payment is cancelled', function () {
    $advance = downIssued(300_000, false);
    $final = downFinal();
    downService()->takeOff($final, [$advance->id], $this->admin);
    downService()->discard($final->refresh(), $this->admin);
    expect($advance->refresh()->taken_off_by_id)->toBeNull();

    $final = downFinal();
    downService()->takeOff($final, [$advance->id], $this->admin);
    downService()->cancel($advance->refresh(), $this->admin);
    expect($final->refresh()->net_minor)->toBe(1_000_000)->and($advance->refresh()->taken_off_by_id)->toBeNull();
});

it('takes the same down payments off again when the final invoice is corrected', function () {
    $advance = downIssued(300_000);
    $final = downFinal();
    downService()->takeOff($final, [$advance->id], $this->admin);
    $final = downService()->finalizeUnseen($final->refresh(), $this->admin)->refresh();
    $corrected = downService()->correct($final, $this->admin)->refresh();
    expect($corrected->net_minor)->toBe(700_000)->and($advance->refresh()->taken_off_by_id)->toBe($corrected->id);

    // A copy is a new supply and takes nothing off; the copy of a down payment is one.
    expect(downService()->copy($final->refresh(), $this->admin)->net_minor)->toBe(1_000_000)
        ->and(downService()->copy($advance->refresh(), $this->admin)->advance)->toBeTrue();
});

it('keeps time to the cent beside the down payments of a corrected final invoice (S-1857)', function () {
    $advance = downIssued(100_000);
    $final = downFinal('2500');
    // 1000 minutes at 150.00; 16.6667 hours would be 2500.01.
    InvoiceLine::query()->where('invoice_id', $final->id)->update(['minutes' => 1000, 'quantity' => null, 'unit' => 'hour', 'unit_price' => '150.0000', 'net_minor' => 250_000]);
    downService()->takeOff($final->refresh(), [$advance->id], $this->admin);
    $final = downService()->finalizeUnseen($final->refresh(), $this->admin)->refresh();
    $corrected = downService()->correct($final, $this->admin)->refresh();
    $corrected->update(['fiscal_reference' => 'BF-F2']);
    $corrected = downService()->finalizeUnseen($corrected->refresh(), $this->admin)->refresh();
    expect([$final->net_minor, $corrected->net_minor, $corrected->content()['before_advances']])->toEqual([150_000, 150_000, $final->content()['before_advances']])
        ->and($corrected->content()['lines'])->toEqual($final->content()['lines']);
});

it('gives back at most the rest with a credit note', function () {
    $advance = downIssued(300_000);
    $final = downFinal();
    downService()->takeOff($final, [$advance->id], $this->admin);
    $final = downService()->finalizeUnseen($final->refresh(), $this->admin)->refresh();
    downRefused(fn () => downService()->credit($final, [1 => 700_001], 'x', $this->admin), 'More than');
    $note = downService()->credit($final->refresh(), [1 => 700_000], 'All of the rest', $this->admin)->refresh();
    expect($note->gross_minor)->toBe(-700_000)
        ->and($note->content())->not->toHaveKeys(['before_advances', 'advances'])
        ->and($final->refresh()->openMinor())->toBe(0);
});

it('counts the supply once in the books', function () {
    $advance = downIssued(300_000);
    $final = downFinal();
    downService()->takeOff($final, [$advance->id], $this->admin);
    downService()->finalizeUnseen($final->refresh(), $this->admin);
    $documents = array_filter(app(Ledger::class)->entries('2026-01-01', '2026-12-31'), fn (array $e): bool => $e['type'] === 'invoice');
    expect(array_sum(array_column($documents, 'net_minor')))->toBe(1_000_000);
    // The accountant sees which one was asked for before the work.
    expect(array_column(app(Ledger::class)->table('2026-01-01', '2026-12-31')['rows'], 1))->toBe(['Down payment', 'Invoice', 'Payment']);
});

it('names every down payment in both forms of the e-invoice, in the order they were made', function (string $format, string $path, int $count, int $referenced) {
    $customer = downCustomer(['einvoice_format' => $format, 'leitweg_id' => '04011000-1234512345-06', 'currency' => 'EUR'], 'EUR', 'DE');
    $advances = array_map(fn (int $net): Invoice => downIssued($net, true, $customer), array_slice([300_000, 100_000, 50_000], 0, $count));
    $final = downFinal('10000', $customer);
    downService()->takeOff($final, array_map(fn (Invoice $i): string => $i->id, $advances), $this->admin);
    $xml = downService()->finalizeUnseen($final->refresh(), $this->admin)->refresh()->content()['xml'];
    $x = new DOMXPath(tap(new DOMDocument, fn (DOMDocument $d) => $d->loadXML($xml)));
    expect(array_map(fn (DOMNode $n): string => trim((string) $n->nodeValue), iterator_to_array($x->query($path), false)))->toBe(array_map(fn (Invoice $i): string => (string) $i->number, array_slice($advances, 0, $referenced)));
    // In words all of them stand in both.
    foreach ($advances as $advance) {
        expect($x->evaluate('string(/)'))->toContain("Less down payment {$advance->number}");
    }
})->with([
    'CII, one' => ['xrechnung_cii', '//*[local-name()="InvoiceReferencedDocument"]/*[local-name()="IssuerAssignedID"]', 1, 1],
    // Its schema has room for one: an incomplete list would be wrong, so there is none.
    'CII, three' => ['xrechnung_cii', '//*[local-name()="InvoiceReferencedDocument"]/*[local-name()="IssuerAssignedID"]', 3, 0],
    'UBL, three' => ['xrechnung_ubl', '/*/*[local-name()="BillingReference"]/*[local-name()="InvoiceDocumentReference"]/*[local-name()="ID"]', 3, 3],
]);

// Naming the cancelled invoice beside only some of its down payments would read as a complete list.
it('names only the cancelled invoice in the e-invoice that cancels a final invoice', function (string $format, string $path) {
    $customer = downCustomer(['einvoice_format' => $format, 'leitweg_id' => '04011000-1234512345-06', 'currency' => 'EUR'], 'EUR', 'DE');
    $advances = array_map(fn (int $net): Invoice => downIssued($net, true, $customer), [300_000, 100_000]);
    $final = downFinal('10000', $customer);
    downService()->takeOff($final, array_map(fn (Invoice $i): string => $i->id, $advances), $this->admin);
    $issued = downService()->finalizeUnseen($final->refresh(), $this->admin)->refresh();
    $xml = downService()->cancel($issued, $this->admin)->refresh()->content()['xml'];
    $x = new DOMXPath(tap(new DOMDocument, fn (DOMDocument $d) => $d->loadXML($xml)));
    expect(array_map(fn (DOMNode $n): string => trim((string) $n->nodeValue), iterator_to_array($x->query($path), false)))->toBe([(string) $issued->number]);
})->with([
    'CII' => ['xrechnung_cii', '//*[local-name()="InvoiceReferencedDocument"]/*[local-name()="IssuerAssignedID"]'],
    'UBL' => ['xrechnung_ubl', '/*/*[local-name()="BillingReference"]/*[local-name()="InvoiceDocumentReference"]/*[local-name()="ID"]'],
]);

it('counts a final invoice with nothing left to pay as paid, also for other modules', function () {
    $advance = downIssued(1_000_000);
    $final = downFinal();
    downService()->takeOff($final, [$advance->id], $this->admin);
    $final = downService()->finalizeUnseen($final->refresh(), $this->admin)->refresh();
    expect($final->gross_minor)->toBe(0)->and(app(Drafts::class)->state($final->id))->toMatchArray(['paid' => true, 'settled' => true, 'void' => false]);
});

it('works with VAT when the rules are switched on', function () {
    config(['projektrack.down_payments' => ['BA' => ['registered']]]);
    downSeller('registered');
    $advance = downIssued(300_000);
    expect([$advance->gross_minor, $advance->tax_minor])->toBe([351_000, 51_000]);
    $final = downFinal();
    downService()->takeOff($final, [$advance->id], $this->admin);
    $issued = downService()->finalizeUnseen($final->refresh(), $this->admin)->refresh();
    $content = $issued->content();
    expect([$content['before_advances']['gross_minor'], $content['before_advances']['tax_minor']])->toBe([1_170_000, 170_000])
        ->and([$content['advances'][0]['gross_minor'], $content['advances'][0]['tax_minor']])->toBe([351_000, 51_000])
        ->and([$issued->gross_minor, $issued->tax_minor, $issued->net_minor])->toBe([819_000, 119_000, 700_000]);
    expect(html_entity_decode(strip_tags(downHtml($issued))))->toContain('11,700.00')->toContain('1,700.00')->toContain('510.00')->toContain('8,190.00');
});

it('takes the tax of the down payment off to the cent, whatever the rounding', function () {
    config(['projektrack.down_payments' => ['BA' => ['registered']]]);
    downSeller('registered');
    // 17 % of 0.03 is 0.0051, so one down payment has a cent of tax and the whole of 0.10 has two.
    $advances = [downIssued(3), downIssued(3)];
    $final = downFinal('0.10');
    downService()->takeOff($final, array_map(fn (Invoice $i): string => $i->id, $advances), $this->admin);
    $issued = downService()->finalizeUnseen($final->refresh(), $this->admin)->refresh();
    expect($issued->tax_minor + array_sum(array_map(fn (Invoice $i): int => $i->tax_minor, $advances)))->toBe($issued->content()['before_advances']['tax_minor'])
        ->and($issued->gross_minor)->toBe($issued->net_minor + $issued->tax_minor);
});

it('is stopped when the tax of the down payment is another one than that of the supply', function () {
    config(['projektrack.down_payments' => ['BA' => ['registered', 'not_registered']]]);
    $advance = downIssued(300_000);
    $this->travelTo('2026-07-20 09:00:00');
    app(CompanyBasics::class)->change(['vat_status' => 'registered', 'vat_status_from' => '2026-07-15', 'vat_status_confirmed' => true, 'vat_id' => '200000000000'], $this->admin);
    app()->forgetScopedInstances();
    $final = downService()->draft($this->customer->id, '2026-07-16', '2026-07-20', [['description' => 'Work', 'quantity' => '1', 'unit' => 'piece', 'unit_price' => '10000', 'rate_class' => 'standard']], $this->admin);
    downService()->takeOff($final, [$advance->id], $this->admin);
    expect(downProblems($final))->toContain('advance_tax');
});

it('is not offered to any other seller', function (string $country, string $status) {
    $settled = config('projektrack.down_payments');
    // Written while it was still offered.
    config(['projektrack.down_payments' => [$country => [$status]]]);
    downSeller($status, $country);
    $draft = downService()->downPayment($this->customer->id, null, 'BAM', ['standard' => 5], null, 5, '', $this->admin);
    config(['projektrack.down_payments' => $settled]);
    downRefused(fn () => downService()->downPayment($this->customer->id, null, 'BAM', ['standard' => 5], null, 5, '', $this->admin), 'not settled');
    expect(downProblems($draft))->toContain('advance_closed');

    Sanctum::actingAs($this->admin, ['invoices:read', 'invoices:write']);
    $this->postJson('/api/v1/invoices/down-payment', ['company_id' => $this->customer->id, 'amount' => '100'])
        ->assertUnprocessable()->assertJsonValidationErrors(['down_payment']);
    expect(Invoice::query()->where('advance', true)->count())->toBe(1);
})->with([['BA', 'registered'], ['DE', 'registered'], ['DE', 'small_business']]);

it('names the amount paid before and the down payment in the e-invoice', function (string $format, string $type) {
    $customer = downCustomer(['einvoice_format' => $format, 'leitweg_id' => '04011000-1234512345-06', 'currency' => 'EUR'], 'EUR', 'DE');
    $one = downIssued(300_000, true, $customer);
    $two = downIssued(100_000, true, $customer);
    $xml = fn (Invoice $i): SimpleXMLElement => new SimpleXMLElement((string) $i->content()['xml']);
    $value = fn (SimpleXMLElement $x, string $name): array => array_map(strval(...), $x->xpath("//*[local-name()='{$name}']") ?: []);
    expect($value($xml($one), $format === 'xrechnung_ubl' ? 'InvoiceTypeCode' : 'TypeCode')[0])->toBe($type);

    $final = downFinal('10000', $customer);
    downService()->takeOff($final, [$one->id, $two->id], $this->admin);
    $issued = $xml(downService()->finalizeUnseen($final->refresh(), $this->admin)->refresh());
    [$total, $prepaid, $due] = $format === 'xrechnung_ubl' ? ['TaxInclusiveAmount', 'PrepaidAmount', 'PayableAmount'] : ['GrandTotalAmount', 'TotalPrepaidAmount', 'DuePayableAmount'];
    expect($value($issued, $total))->toBe(['10000.00'])
        ->and($value($issued, $prepaid))->toBe(['4000.00'])
        ->and($value($issued, $due))->toBe(['6000.00']);
    $all = $issued->asXML();
    expect($all)->toContain((string) $one->number)->toContain((string) $two->number);
    if ($format !== 'xrechnung_ubl') {
        expect(app(EInvoice::class)->validate((string) $all))->toBe([]);
    }
})->with([['zugferd', '386'], ['xrechnung_cii', '326'], ['xrechnung_ubl', '326']]);

it('does it all over the API', function () {
    Sanctum::actingAs($this->admin, ['invoices:read', 'invoices:write']);
    $made = $this->postJson('/api/v1/invoices/down-payment', ['company_id' => $this->customer->id, 'base' => '10000', 'percent' => '30', 'reference' => 'Order 5'])
        ->assertCreated()->assertJsonPath('down_payment', true)->assertJsonPath('net_minor', 300_000)->json('id');
    $advance = Invoice::query()->findOrFail($made);
    $advance->update(['fiscal_reference' => 'BF-1']);
    downService()->finalizeUnseen($advance, $this->admin);
    downService()->pay($advance->refresh(), '2026-07-05', 300_000, null, $this->admin);

    $final = downFinal();
    $lines = [['description' => 'Work', 'quantity' => '1', 'unit' => 'piece', 'unit_price' => '10000', 'rate_class' => 'standard']];
    $body = ['service_from' => '2026-07-01', 'service_to' => '2026-07-05', 'lines' => $lines];
    $this->putJson("/api/v1/invoices/{$final->id}", [...$body, 'down_payments' => [$made]])->assertOk()
        ->assertJsonPath('net_minor', 700_000)->assertJsonPath('gross_minor', 700_000)
        ->assertJsonPath('before_down_payments.gross_minor', 1_000_000)
        ->assertJsonPath('down_payments.0.number', $advance->refresh()->number);
    // Left out, they stay; an empty list takes them away.
    $this->putJson("/api/v1/invoices/{$final->id}", $body)->assertOk()->assertJsonPath('net_minor', 700_000);
    $this->putJson("/api/v1/invoices/{$final->id}", [...$body, 'down_payments' => []])->assertOk()->assertJsonPath('net_minor', 1_000_000)->assertJsonPath('before_down_payments', null);
    $this->getJson("/api/v1/invoices/{$final->id}/preview")->assertOk()->assertJsonPath('to_pay_minor', 1_000_000);

    $this->postJson('/api/v1/invoices/down-payment', ['amount' => '1'])->assertUnprocessable();
    $this->postJson('/api/v1/invoices/down-payment', ['company_id' => $this->customer->id, 'amount' => '1', 'percent' => '30'])->assertUnprocessable();
    $this->postJson('/api/v1/invoices/down-payment', ['company_id' => $this->customer->id, 'percent' => '30'])->assertUnprocessable();
});

it('takes customer and currency from the project', function () {
    $project = Project::query()->create(['number' => 'P-9', 'name' => 'Nine', 'company_id' => $this->customer->id, 'status' => 'active', 'currency' => 'BAM', 'billing_model' => 'time_and_material']);
    $this->post('/invoices/down-payment', ['project_id' => $project->id, 'amount' => '250,50'])->assertSessionHasNoErrors()->assertRedirect();
    $draft = Invoice::query()->where('advance', true)->sole();
    expect($draft->project_id)->toBe($project->id)->and($draft->company_id)->toBe($this->customer->id)->and($draft->net_minor)->toBe(25_050);
});

it('names the contract when the reference is the number of one of the customer', function () {
    $project = Project::query()->create(['number' => 'P-9', 'name' => 'Nine', 'company_id' => $this->customer->id, 'status' => 'active', 'currency' => 'BAM', 'billing_model' => 'fixed_price']);
    foreach (['SOW-1', 'SOW-2'] as $number) {
        Contract::query()->create(['project_id' => $project->id, 'number' => $number, 'contract_type' => 'fixed_price', 'status' => 'active', 'rounding_minutes' => 1, 'minimum_minutes' => 0]);
    }
    foreach ([[['project_id' => $project->id], 'SOW-2', 'SOW-2'], [['company_id' => $this->customer->id], 'SOW-1', 'SOW-1'], [['project_id' => $project->id], 'Order 5', null]] as [$for, $reference, $contract]) {
        Invoice::query()->where('advance', true)->get()->each(fn (Invoice $i) => downService()->discard($i, $this->admin));
        $this->post('/invoices/down-payment', [...$for, 'amount' => '250', 'reference' => $reference])->assertSessionHasNoErrors()->assertRedirect();
        expect(Invoice::query()->where('advance', true)->sole()->contract_number)->toBe($contract);
    }
});

it('offers to fill in the fiscal number only to who can', function () {
    $draft = downFinal();
    $draft->update(['fiscal_reference' => null]);
    $edit = fn (User $user): array => array_column(array_filter((array) $this->actingAs($user)->get("/invoices/{$draft->id}")->inertiaProps('invoice.problems'), fn (array $p): bool => $p['field'] === 'draft.fiscal_reference'), 'edit');
    expect($edit($this->admin))->toBe([true]);
    $role = Role::query()->create(['key' => 'writer', 'name' => 'Writer'])->refresh();
    app(RoleManager::class)->grant($role, ['invoices.view', 'invoices.create'], $this->admin);
    $writer = User::factory()->withTwoFactor()->create(['locale' => 'en']);
    app(RoleManager::class)->assign($writer, $role);
    app()->forgetScopedInstances();
    expect($edit($writer))->toBe([false]);
});

it('needs the right to write invoices', function () {
    $reader = User::factory()->withTwoFactor()->create(['locale' => 'en']);
    app(RoleManager::class)->assign($reader, Role::query()->where('key', 'tax_adviser')->firstOrFail());
    $this->actingAs($reader)->post('/invoices/down-payment', ['company_id' => $this->customer->id, 'amount' => '1'])->assertForbidden();
});

it('shows on the page what was paid before, what can be taken off and what is to pay', function () {
    $advance = downIssued(300_000);
    $final = downFinal();
    $this->get("/invoices/{$final->id}")->assertInertia(fn (AssertableInertia $page) => $page->component('Invoices::Invoice', false)
        ->where('invoice.advances.0.number', $advance->number)->where('invoice.advances.0.taken', false)->where('invoice.advance', false));
    $lines = [['description' => 'Work', 'quantity' => '1', 'unit' => 'piece', 'unit_price' => '10000', 'rate_class' => 'standard']];
    $body = ['service_from' => '2026-07-01', 'service_to' => '2026-07-05', 'lines' => $lines, 'down_payments' => [$advance->id]];
    $this->postJson("/invoices/{$final->id}/draft-totals", $body)->assertOk()->assertJsonPath('gross_minor', 1_000_000)->assertJsonPath('to_pay_minor', 700_000)->assertJsonPath('discount_minor', 0);
    $this->put("/invoices/{$final->id}", $body)->assertRedirect()->assertSessionHasNoErrors();
    $this->get("/invoices/{$final->id}")->assertInertia(fn (AssertableInertia $page) => $page->component('Invoices::Invoice', false)
        ->where('invoice.advances.0.taken', true)->where('invoice.total.gross_minor', 1_000_000)->where('invoice.gross_minor', 700_000));
    $this->get('/invoices')->assertInertia(fn (AssertableInertia $page) => $page->component('Invoices::Invoices', false)->where('downPayments', true));

    config(['projektrack.down_payments' => []]);
    $this->get('/invoices')->assertInertia(fn (AssertableInertia $page) => $page->component('Invoices::Invoices', false)->where('downPayments', false));
});

it('counts the supply once for the limit of turnover, over the end of the year too', function () {
    $warned = fn (Invoice $draft): bool => array_intersect(downService()->preview($draft->refresh())['warnings'], ['vat_threshold', 'vat_threshold_crossed']) !== [];
    $advance = downIssued(6_000_000);
    $final = downFinal('70000');
    downService()->takeOff($final, [$advance->id], $this->admin);
    // 60,000 KM asked for and 10,000 KM left: 70,000 KM, not 130,000 KM.
    expect($warned($final))->toBeFalse();
    downService()->finalizeUnseen($final, $this->admin);
    expect($warned(downFinal('9000')))->toBeFalse()->and($warned(downFinal('30000')))->toBeTrue();
    // The new year starts at nothing.
    $this->travelTo('2027-01-05 09:00:00');
    app()->forgetScopedInstances();
    expect($warned(downFinal('30000')))->toBeFalse();
});

it('says that a down payment is held by an invoice given back in full', function () {
    $advance = downIssued(300_000);
    $first = downFinal();
    downService()->takeOff($first, [$advance->id], $this->admin);
    $first = downService()->finalizeUnseen($first->refresh(), $this->admin)->refresh();
    downService()->pay($first, '2026-07-05', 700_000, null, $this->admin);
    $second = downFinal();
    // While the first stands, the down payment is where it belongs.
    expect(downService()->preview($second)['warnings'])->not->toContain('advance_held');
    downService()->credit($first->refresh(), [1 => 700_000], 'Written anew', $this->admin);
    expect(downService()->preview($second)['warnings'])->toContain('advance_held');
    expect(implode(' ', $this->get("/invoices/{$second->id}")->inertiaProps('invoice.warnings')))->toContain((string) $advance->number)->toContain((string) $first->number);
});

it('says nothing when the down payments paid the whole invoice', function () {
    $advance = downIssued(1_000_000);
    $first = downFinal();
    downService()->takeOff($first, [$advance->id], $this->admin);
    $first = downService()->finalizeUnseen($first->refresh(), $this->admin)->refresh();
    expect($first->gross_minor)->toBe(0)->and(downService()->preview(downFinal())['warnings'])->not->toContain('advance_held');
    // Nothing is to pay: no day, no terms, and it stands with the paid ones.
    $text = html_entity_decode(strip_tags(downHtml($first)));
    expect($text)->not->toContain('Due date')->not->toContain('Please pay by');
    $this->get('/invoices?status=paid')->assertInertia(fn (AssertableInertia $p) => $p->where('counts.paid', 2)->has('invoices.data', 2));
    expect(app(Drafts::class)->state($first->id)['void'] ?? null)->toBeFalse();
});

it('says that a down payment is in another draft or in another currency', function () {
    $advance = downIssued(300_000);
    $first = downFinal();
    downService()->takeOff($first, [$advance->id], $this->admin);
    $second = downFinal();
    expect(downService()->preview($second)['warnings'])->toContain('advance_in_draft')->not->toContain('advance_left');

    downService()->discard($first->refresh(), $this->admin);
    downService()->changeCurrency($second->refresh(), 'EUR', $this->admin);
    expect(downService()->preview($second->refresh())['warnings'])->toContain('advance_currency')->not->toContain('advance_left');
    expect(implode(' ', $this->get("/invoices/{$second->id}")->inertiaProps('invoice.warnings')))->toContain((string) $advance->number);
});

it('says on a correction too that a down payment was forgotten', function () {
    downIssued(300_000);
    $wrong = downService()->finalizeUnseen(downFinal(), $this->admin)->refresh();
    $correction = downService()->correct($wrong, $this->admin);
    expect(downService()->preview($correction)['warnings'])->toContain('advance_left');
});

it('says on a second down payment that the first one is not taken off yet', function () {
    $draft = fn (): Invoice => downService()->downPayment($this->customer->id, null, 'BAM', ['standard' => 1_000_000], 600_000, null, 'Q-1', $this->admin);
    expect(downService()->preview($draft())['warnings'])->not->toContain('advance_more');
    downIssued(600_000);
    expect(downService()->preview($draft())['warnings'])->toContain('advance_more')->not->toContain('advance_left');
});

it('takes a down payment off although the customer has a VAT number since', function () {
    $customer = downCustomer(['currency' => 'EUR'], 'EUR', 'DE');
    DB::table('company_tax_profiles')->where('company_id', $customer->id)->update(['vat_id' => null]);
    $advance = downIssued(300_000, true, $customer);
    DB::table('company_tax_profiles')->where('company_id', $customer->id)->update(['vat_id' => 'DE123456789']);
    $final = downFinal('10000', $customer);
    downService()->takeOff($final, [$advance->id], $this->admin);
    expect($advance->content()['groups'][0]['category'])->not->toBe(downService()->preview($final->refresh())['totals']->groups[0]['category'])
        ->and(downProblems($final))->toBe([])->and($final->refresh()->net_minor)->toBe(700_000);
});

it('gives the KM value of what is to pay, so both documents add up to the whole', function () {
    $customer = downCustomer(['currency' => 'EUR'], 'EUR', 'DE');
    $advance = downIssued(300_000, true, $customer);
    $final = downFinal('10000', $customer);
    downService()->takeOff($final, [$advance->id], $this->admin);
    $issued = downService()->finalizeUnseen($final->refresh(), $this->admin)->refresh();
    expect([$advance->content()['counter']['gross_minor'], $issued->content()['counter']['gross_minor']])->toBe([586_749, 1_369_081]);
    $back = downService()->cancel($issued, $this->admin)->refresh();
    expect($back->content()['counter']['gross_minor'])->toBe(-1_369_081);
});

it('claims no delivery in the e-invoice of a down payment', function (string $format) {
    $customer = downCustomer(['einvoice_format' => $format, 'leitweg_id' => '04011000-1234512345-06', 'currency' => 'EUR'], 'EUR', 'DE');
    $advance = downIssued(300_000, false, $customer);
    $note = downService()->credit($advance, [1 => 100_000], 'Less', $this->admin)->refresh();
    foreach ([$advance, $note] as $document) {
        expect((string) $document->content()['xml'])->not->toMatch('/ActualDelivery|BillingSpecifiedPeriod|InvoicePeriod/');
    }
    expect((string) downService()->finalizeUnseen(downFinal('100', $customer), $this->admin)->refresh()->content()['xml'])->toMatch('/ActualDelivery/');
})->with(['zugferd', 'xrechnung_cii', 'xrechnung_ubl']);

it('lets go of a down payment that is given back in full while a draft holds it', function () {
    $advance = downIssued(300_000, false);
    $final = downFinal();
    downService()->takeOff($final, [$advance->id], $this->admin);
    downService()->credit($advance->refresh(), [1 => 300_000], 'Not needed', $this->admin);
    expect($advance->refresh()->taken_off_by_id)->toBeNull()->and($final->refresh()->net_minor)->toBe(1_000_000)->and(downProblems($final))->toBe([]);
});
