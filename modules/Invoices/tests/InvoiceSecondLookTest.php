<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Authorization\RoleManager;
use App\Domain\Tax\TaxCase;
use App\Models\ApiToken;
use App\Models\AuditEntry;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Modules\TenantModules;
use App\SecondLook\SecondLook;
use App\SecondLook\SecondLookNeeded;
use App\SecondLook\SecondLookNotice;
use App\Settings\Settings;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia;
use Modules\Crm\Domain\Address;
use Modules\Crm\Domain\Companies;
use Modules\Crm\Domain\Company;
use Modules\Crm\Domain\CompanyTaxProfile;
use Modules\Invoices\Domain\DocumentLooks;
use Modules\Invoices\Domain\Invoice;
use Modules\Invoices\Domain\Invoices;
use Modules\Invoices\Domain\RecurringInvoices;
use Modules\Invoices\Domain\SalesTaxes;

/*
 * S-1891: the yes of a second person before an invoice, a cancellation or a credit note gets its number.
 */

beforeEach(function () {
    $this->travelTo('2027-03-01 09:00:00');
    $this->tenant->update(['country_code' => 'BA', 'base_currency' => 'BAM', 'timezone' => 'Europe/Sarajevo']);
    app(TenantModules::class)->enable('invoices');
    app()->forgetScopedInstances();
    Notification::fake();
    $this->amra = issuePerson('admin', 'Amra');
    $this->emir = issuePerson('controller', 'Emir');
    $this->tarik = issuePerson('controller', 'Tarik');
    app(Settings::class)->save('invoices', ['legal_name' => 'Demo d.o.o.', 'street' => 'Ulica 1', 'postal_code' => '72270', 'city' => 'Travnik', 'tax_number' => '4200000000009', 'vat_status' => 'registered', 'vat_id' => '200000000009', 'legal_texts_confirmed' => true, 'approval_from' => '1000'], $this->amra);
    app()->forgetScopedInstances();
    $this->client = app(Companies::class)->create([
        'company' => ['name' => 'Client', 'kind' => 'customer', 'document_locale' => 'en', 'currency' => 'BAM', 'payment_days' => 14, 'einvoice_format' => 'pdf'],
        'tax' => ['tax_status' => 'domestic', 'country_code' => 'BA', 'vat_id' => '200000000017'],
        'address' => ['line1' => 'Ulica 2', 'city' => 'Zenica', 'postal_code' => '72000', 'country_code' => 'BA'],
    ], $this->amra)->id;
});

function issuePerson(string $role, string $name): User
{
    $user = User::factory()->withTwoFactor()->create(['locale' => 'en', 'name' => $name]);
    app(RoleManager::class)->assign($user, Role::query()->where('key', $role)->firstOrFail());
    app()->forgetScopedInstances();

    return $user;
}

function issueFrom(?string $amount): void
{
    app(Settings::class)->save('invoices', ['approval_from' => $amount], test()->amra, only: true);
    app()->forgetScopedInstances();
}

/** @return list<array<string, mixed>> */
function issueLines(string $price): array
{
    return [['description' => 'Work', 'quantity' => '1', 'unit' => 'piece', 'unit_price' => $price, 'rate_class' => 'standard']];
}

/** A draft with the number of its fiscal receipt; the VAT of 17 % comes on top of the price. */
function issueDraft(string $price, ?User $by = null, bool $receipt = true): Invoice
{
    $by ??= test()->emir;
    $draft = app(Invoices::class)->draft(test()->client, '2027-02-01', '2027-02-28', issueLines($price), $by);
    if ($receipt) {
        app(Invoices::class)->setFiscalReference($draft, 'BF-1', null, $by);
    }

    return $draft->refresh();
}

/** @return array<string, mixed> */
function issuePage(Invoice $invoice, User $user): array
{
    $props = [];
    app()->forgetScopedInstances();
    test()->flushSession()->actingAs($user)->get("/invoices/{$invoice->id}")->assertOk()->assertInertia(function (AssertableInertia $page) use (&$props): void {
        $props = $page->toArray()['props'];
    });

    return $props;
}

/** A request of a person who confirmed who they are; the question for the very action is answered by the test case. */
function issueDo(Invoice $invoice, User $user, string $what, array $data = [])
{
    app()->forgetScopedInstances();

    return test()->flushSession()->withSession(['auth.password_confirmed_at' => now()->getTimestamp()])->actingAs($user)->post("/invoices/{$invoice->id}/{$what}", $data);
}

function issueAsk(Invoice $invoice, User $user, array $data = ['action' => 'finalize']): SecondLook
{
    if ($data['action'] === 'finalize') {
        $data['seen'] = issuePage($invoice, $user)['invoice']['seen'];
    }
    issueDo($invoice, $user, 'looks', $data)->assertSessionHasNoErrors()->assertRedirect();

    return SecondLook::query()->where('record_id', $invoice->id)->where('status', 'open')->sole();
}

function issueAnswer(SecondLook $look, User $user, bool $yes = true, ?string $reason = null)
{
    app()->forgetScopedInstances();

    return test()->flushSession()->withSession(['auth.password_confirmed_at' => now()->getTimestamp()])->actingAs($user)->post("/invoices/{$look->record_id}/looks/{$look->id}", ['approved' => $yes, 'reason' => $reason]);
}

function issueNow(Invoice $invoice, User $user)
{
    return issueDo($invoice, $user, 'finalize', ['seen' => issuePage($invoice, $user)['invoice']['seen']]);
}

it('changes nothing while no amount is set', function () {
    issueFrom(null);
    $draft = issueDraft('900000');
    expect(issuePage($draft, $this->emir)['looks'])->toEqual(['needed' => false, 'answers' => []]);
    issueNow($draft, $this->emir)->assertSessionHasNoErrors();
    issueDo($draft, $this->emir, 'cancel')->assertSessionHasNoErrors();
    expect(Invoice::query()->whereNotNull('number')->count())->toBe(2)->and(SecondLook::query()->count())->toBe(0);
});

it('counts the amount with tax and holds it from the limit on', function () {
    $below = issueDraft('854.69');
    $from = issueDraft('854.70');
    expect(issuePage($below, $this->emir)['invoice']['gross_minor'])->toBe(99_999)->and(issuePage($from, $this->emir)['invoice']['gross_minor'])->toBe(100_000);
    issueNow($below, $this->emir)->assertSessionHasNoErrors();
    issueNow($from, $this->emir)->assertSessionHasErrors('second_look');
    expect($from->refresh()->status)->toBe('draft')->and($from->number)->toBeNull();
});

it('gives the number only when it is issued after the yes, without a gap', function () {
    $large = issueDraft('1200');
    issueNow($large, $this->emir)->assertSessionHasErrors('second_look');
    $look = issueAsk($large, $this->emir);
    Notification::assertSentTo([$this->amra, $this->tarik], SecondLookNotice::class);
    Notification::assertNotSentTo($this->emir, SecondLookNotice::class);
    issueNow($large, $this->emir)->assertSessionHasErrors('second_look');
    issueAnswer($look, $this->amra)->assertSessionHasNoErrors();
    expect($large->refresh()->number)->toBeNull();

    // Another one goes out in between and takes the first number.
    $small = issueDraft('100');
    issueNow($small, $this->emir)->assertSessionHasNoErrors();
    issueNow($large, $this->emir)->assertSessionHasNoErrors();
    expect([$small->refresh()->series_value, $large->refresh()->series_value])->toBe([1, 2])
        ->and($look->refresh()->used_at)->not->toBeNull()
        ->and(AuditEntry::query()->whereIn('action', ['invoices.second_look_asked', 'invoices.second_look_given'])->count())->toBe(2);
});

it('needs the yes again when a text, the tax case, the day it is due or a price was changed', function (string $what) {
    $draft = issueDraft('1200');
    issueAnswer(issueAsk($draft, $this->emir), $this->amra)->assertSessionHasNoErrors();
    expect(issuePage($draft, $this->emir)['looks']['answers'][0]['current'])->toBeTrue();
    match ($what) {
        'text' => app(Invoices::class)->setTexts($draft, 'New words', null, $this->emir),
        'tax case' => app(Invoices::class)->override($draft, TaxCase::BaExportService, 'A synthetic reason of twenty letters', $this->amra),
        'due' => $draft->update(['payment_days' => 90]),
        'price' => $draft->lines()->firstOrFail()->update(['unit_price' => '1200.01', 'net_minor' => 120_001]),
    };
    expect(issuePage($draft->refresh(), $this->emir)['looks']['answers'][0]['current'])->toBeFalse();
    expect(fn () => app(Invoices::class)->finalizeUnseen($draft->refresh(), $this->emir))->toThrow($what === 'tax case' ? ValidationException::class : SecondLookNeeded::class);
    expect($draft->refresh()->number)->toBeNull();
})->with(['text', 'tax case', 'due', 'price']);

it('can be asked for before the fiscal receipt is printed, and its number does not undo the yes', function () {
    $draft = issueDraft('1200', receipt: false);
    expect(issuePage($draft, $this->emir)['invoice']['problems'])->toHaveCount(1);
    issueAnswer(issueAsk($draft, $this->emir), $this->amra)->assertSessionHasNoErrors();
    issueNow($draft, $this->emir)->assertSessionHasErrors('invoice');
    app(Invoices::class)->setFiscalReference($draft->refresh(), 'BF-9', null, $this->emir);
    issueNow($draft, $this->emir)->assertSessionHasNoErrors();
    expect($draft->refresh()->fiscal_reference)->toBe('BF-9')->and($draft->number)->not->toBeNull();
});

it('keeps the yes for a down payment on the next day', function () {
    config(['projektrack.down_payments' => ['BA' => ['registered']]]);
    $draft = app(Invoices::class)->downPayment($this->client, null, 'BAM', ['standard' => 200_000], 1_000_000, null, 'Order 1', $this->emir);
    app(Invoices::class)->setFiscalReference($draft, 'BF-2', null, $this->emir);
    issueAnswer(issueAsk($draft, $this->emir), $this->amra)->assertSessionHasNoErrors();
    $this->travelTo('2027-03-02 09:00:00');
    issueNow($draft, $this->emir)->assertSessionHasNoErrors();
});

it('lets nobody approve what they wrote, changed last or asked for', function () {
    $draft = issueDraft('1200', $this->tarik);
    app(Invoices::class)->setTexts($draft, 'Words', null, $this->emir);
    $look = issueAsk($draft, $this->emir);
    foreach ([$this->tarik, $this->emir] as $person) {
        expect(issuePage($draft, $person)['looks']['answers'][0]['can_decide'])->toBeFalse();
        issueAnswer($look, $person)->assertSessionHasErrors('second_look');
    }
    expect($look->refresh()->status)->toBe('open');
    issueAnswer($look, $this->amra)->assertSessionHasNoErrors();
});

it('needs the yes to cancel, by the amount without its sign, for this reason and no other', function () {
    issueFrom(null);
    $invoice = issueDraft('1200');
    issueNow($invoice, $this->emir)->assertSessionHasNoErrors();
    $hash = $invoice->refresh()->content_hash;
    // Switched on later: what was issued before stays as it is.
    issueFrom('1000');
    expect(issuePage($invoice, $this->emir)['looks'])->toEqual(['needed' => false, 'answers' => []])->and($invoice->refresh()->content_hash)->toBe($hash);

    issueDo($invoice, $this->emir, 'cancel')->assertSessionHasErrors('second_look');
    // A correction cancels as well.
    issueDo($invoice, $this->emir, 'correct')->assertSessionHasErrors('second_look');
    $look = issueAsk($invoice, $this->emir, ['action' => 'cancel', 'reason' => 'Wrong client']);
    expect($look->amount_minor)->toBe(140_400);
    issueAnswer($look, $this->amra)->assertSessionHasNoErrors();
    issueDo($invoice, $this->emir, 'cancel', ['reason' => 'Another reason'])->assertSessionHasErrors('second_look');
    expect(Invoice::query()->whereNotNull('number')->count())->toBe(1);
    issueDo($invoice, $this->emir, 'cancel', ['reason' => 'Wrong client'])->assertSessionHasNoErrors();
    expect($invoice->refresh()->status)->toBe('cancelled')->and(Invoice::query()->where('kind', 'cancellation')->sole()->gross_minor)->toBe(-140_400);
});

it('needs the yes for a credit note and to take it back, for the lines that were shown', function () {
    issueFrom(null);
    $invoice = issueDraft('3000');
    issueNow($invoice, $this->emir)->assertSessionHasNoErrors();
    issueFrom('1000');
    $position = $invoice->refresh()->content()['lines'][0]['position'];
    issueDo($invoice, $this->emir, 'credit', ['lines' => [$position => '100'], 'reason' => 'Small'])->assertSessionHasNoErrors();
    issueDo($invoice, $this->emir, 'credit', ['lines' => [$position => '1000'], 'reason' => 'Large'])->assertSessionHasErrors('second_look');
    $look = issueAsk($invoice, $this->emir, ['action' => 'credit', 'lines' => [$position => '1000'], 'reason' => 'Large']);
    $shown = issuePage($invoice, $this->amra)['looks']['answers'][0];
    expect($shown['details'])->toEqual(['reason' => 'Large', 'lines' => [$position => '1000.00'], 'before' => '117.00'])
        // With the 117.00 that were given back before.
        ->and($shown['amount_minor'])->toBe(128_700)->and($shown['can_decide'])->toBeTrue();
    issueAnswer($look, $this->amra)->assertSessionHasNoErrors();
    issueDo($invoice, $this->emir, 'credit', ['lines' => [$position => '1500'], 'reason' => 'Large'])->assertSessionHasErrors('second_look');
    issueDo($invoice, $this->emir, 'credit', ['lines' => [$position => '1000'], 'reason' => 'Large'])->assertSessionHasNoErrors();
    // Once.
    issueDo($invoice, $this->emir, 'credit', ['lines' => [$position => '1000'], 'reason' => 'Large'])->assertSessionHasErrors('second_look');
    $note = Invoice::query()->where('kind', 'credit_note')->orderByDesc('series_value')->firstOrFail();
    issueDo($note, $this->emir, 'cancel', ['reason' => 'Too much'])->assertSessionHasErrors('second_look');
    issueAnswer(issueAsk($note, $this->emir, ['action' => 'cancel', 'reason' => 'Too much']), $this->tarik)->assertSessionHasNoErrors();
    issueDo($note, $this->emir, 'cancel', ['reason' => 'Too much'])->assertSessionHasNoErrors();
});

it('leaves a repeated invoice as a draft and asks once, but never the one who wrote the plan', function () {
    app(RecurringInvoices::class)->create(['company_id' => $this->client, 'title' => 'Maintenance', 'starts_on' => '2027-03-01', 'months' => 1, 'ends_on' => null, 'in_advance' => true, 'contract_id' => null, 'lines' => issueLines('2000')], $this->emir);
    $run = function (): void {
        Artisan::call('projektrack:invoices:recurring');
        app(TenantContext::class)->set(Tenant::query()->findOrFail($this->emir->tenant_id));
        app()->forgetScopedInstances();
        app(TenantContext::class)->set(Tenant::query()->findOrFail($this->emir->tenant_id));
    };
    $run();
    $run();
    $draft = Invoice::query()->sole();
    $look = SecondLook::query()->sole();
    expect($draft->status)->toBe('draft')->and($draft->number)->toBeNull()->and($look->asked_by)->toBeNull();
    Notification::assertSentToTimes($this->amra, SecondLookNotice::class, 1);
    Notification::assertNotSentTo($this->emir, SecondLookNotice::class);
    issueAnswer($look, $this->emir)->assertSessionHasErrors('second_look');
    issueAnswer($look, $this->amra)->assertSessionHasNoErrors();
    app(Invoices::class)->setFiscalReference($draft, 'BF-3', null, $this->emir);
    issueNow($draft, $this->emir)->assertSessionHasNoErrors();
});

it('refuses in the API too, asks there, and lets no app decide', function () {
    $draft = issueDraft('1200');
    $call = function (User $user, string $method, string $path, array $data = [], ?string $app = null) {
        auth()->forgetGuards();
        app()->forgetScopedInstances();
        $made = $user->createToken('t', ['invoices:read', 'invoices:issue'], now()->addDay());
        if ($app !== null) {
            ApiToken::query()->whereKey($made->accessToken->getKey())->update(['app_id' => $app]);
        }

        return $this->withToken($made->plainTextToken)->json($method, "/api/v1/invoices/{$path}", $data);
    };
    app(RoleManager::class)->grant(Role::query()->where('key', 'controller')->firstOrFail(), ['core.api_tokens.manage']);
    $seen = $call($this->tarik, 'GET', "{$draft->id}/preview")->assertOk()->json('seen');
    $call($this->tarik, 'POST', "{$draft->id}/finalize", ['seen' => $seen])->assertStatus(422)->assertJsonValidationErrors('second_look');
    $id = $call($this->tarik, 'POST', "{$draft->id}/looks", ['action' => 'finalize', 'seen' => $seen])->assertOk()->assertJsonPath('looks.needed', true)->json('looks.answers.0.id');
    $call($this->amra, 'POST', "{$draft->id}/looks/{$id}", ['approved' => true], '01JD8QA2H6W4C8E0G2J4L6N8Q0')->assertForbidden();
    expect(SecondLook::query()->sole()->status)->toBe('open');
    $call($this->amra, 'POST', "{$draft->id}/looks/{$id}", ['approved' => true])->assertOk()->assertJsonPath('looks.answers.0.status', 'approved');
    $call($this->tarik, 'POST', "{$draft->id}/finalize", ['seen' => $seen])->assertOk()->assertJsonPath('status', 'finalized');
    $call($this->tarik, 'POST', "{$draft->id}/cancel")->assertStatus(422)->assertJsonValidationErrors('second_look');
});

it('asks for the right of the act itself', function () {
    $draft = issueDraft('1200');
    app(RoleManager::class)->revokePermissions(Role::query()->where('key', 'controller')->firstOrFail(), ['invoices.finalize']);
    issueDo($draft, $this->emir, 'looks', ['action' => 'finalize', 'seen' => str_repeat('a', 64)])->assertForbidden();
    $look = issueAsk($draft, $this->amra);
    app(RoleManager::class)->revokePermissions(Role::query()->where('key', 'controller')->firstOrFail(), ['invoices.approve']);
    issueAnswer($look, $this->tarik)->assertForbidden();
});

/** @return array<string, mixed> what the audit log keeps of the newest entry of this kind */
function issueLogged(string $action): array
{
    return AuditEntry::query()->where('action', $action)->orderByDesc('seq')->firstOrFail()->contextData();
}

/** @param array<string, mixed> $tax */
function issueClient(array $tax, string $currency, string $format = 'pdf'): string
{
    return app(Companies::class)->create([
        'company' => ['name' => 'Client abroad', 'kind' => 'customer', 'document_locale' => 'en', 'currency' => $currency, 'payment_days' => 14, 'einvoice_format' => $format, 'leitweg_id' => '04011000-1234512345-06'],
        'tax' => ['vat_id' => null, ...$tax],
        'address' => ['line1' => 'Weg 2', 'city' => 'Ort', 'region' => $tax['country_code'] === 'US' ? 'NY' : null, 'postal_code' => '10001', 'country_code' => $tax['country_code']],
        'contacts' => [['last_name' => 'Amt', 'email' => 'invoice@example.test', 'invoice_recipient' => true]],
    ], test()->amra)->id;
}

/** The company in another country, with its amount as before. */
function issueIn(string $country, string $currency, string $status = 'registered'): void
{
    $tenant = app(TenantContext::class)->current();
    $tenant->update(['country_code' => $country, 'base_currency' => $currency, 'timezone' => 'Europe/Berlin']);
    app(TenantContext::class)->set($tenant->refresh());
    app(Settings::class)->save('invoices', ['tax_number' => '99/999/99999', 'vat_id' => $country === 'DE' ? 'DE999999999' : null, 'vat_status' => $status, 'region' => $country === 'US' ? 'New York' : null, 'iban' => 'DE89 3704 0044 0532 0130 00', 'contact_name' => 'Demo', 'contact_phone' => '+49 000 0000', 'contact_email' => 'billing@example.test'], test()->amra, only: true);
    app()->forgetScopedInstances();
}

/** @param array<string, string> $lines price by tax class */
function issueNeeds(string $client, array $lines): array
{
    $draft = app(Invoices::class)->draft($client, '2027-02-01', '2027-02-28', array_map(fn (string $class, string $price): array => ['description' => 'Work', 'quantity' => '1', 'unit' => 'piece', 'unit_price' => $price, 'rate_class' => $class], array_keys($lines), $lines), test()->emir);

    return [app(Invoices::class)->preview($draft->refresh())['totals']?->grossMinor(), app(Invoices::class)->needsLook($draft->refresh())];
}

it('leaves the evidence of each step in the audit log, with the yes at the act itself', function () {
    $draft = issueDraft('1200');
    $look = issueAsk($draft, $this->emir);
    $terms = ['look' => $look->id, 'mark' => $look->mark, 'limit' => '1000', 'rate' => '1'];
    expect(strlen($look->mark))->toBe(64)->and(issueLogged('invoices.second_look_asked'))->toMatchArray($terms);
    issueAnswer($look, $this->amra, true, 'Selma knows the client')->assertSessionHasNoErrors();
    expect(issueLogged('invoices.second_look_given'))->toMatchArray($terms);
    issueNow($draft, $this->emir)->assertSessionHasNoErrors();
    expect(issueLogged('invoices.second_look_used'))->toMatchArray($terms)->and(issueLogged('invoices.finalized')['look'])->toBe($look->id);

    $cancel = issueAsk($draft, $this->emir, ['action' => 'cancel', 'reason' => 'Wrong client']);
    issueAnswer($cancel, $this->amra)->assertSessionHasNoErrors();
    issueDo($draft, $this->emir, 'cancel', ['reason' => 'Wrong client'])->assertSessionHasNoErrors();
    expect(issueLogged('invoices.second_look_used')['look'])->toBe($cancel->id)->and(issueLogged('invoices.cancelled')['look'])->toBe($cancel->id)
        // What the second person wrote can be forgotten, so it is not in the log.
        ->and(json_encode(AuditEntry::query()->get()->map(fn (AuditEntry $e): array => $e->contextData())))->not->toContain('Selma knows');
});

it('adds up the credit notes on one invoice', function () {
    issueFrom(null);
    $invoice = issueDraft('3000');
    issueNow($invoice, $this->emir)->assertSessionHasNoErrors();
    issueFrom('1000');
    $position = $invoice->refresh()->content()['lines'][0]['position'];
    $credit = fn (string $reason) => issueDo($invoice, $this->emir, 'credit', ['lines' => [$position => '750'], 'reason' => $reason]);
    $credit('First')->assertSessionHasNoErrors();
    foreach (['Second' => 175_500, 'Third' => 263_250, 'Fourth' => 351_000] as $reason => $sum) {
        $credit($reason)->assertSessionHasErrors('second_look');
        $look = issueAsk($invoice, $this->emir, ['action' => 'credit', 'lines' => [$position => '750'], 'reason' => $reason]);
        expect($look->amount_minor)->toBe($sum);
        issueAnswer($look, $this->amra)->assertSessionHasNoErrors();
        $credit($reason)->assertSessionHasNoErrors();
        expect(issueLogged('invoices.credited')['look'])->toBe($look->id);
    }
    expect($invoice->refresh()->credited_minor)->toBe(-351_000);
});

it('counts a note that was taken back no more', function () {
    issueFrom(null);
    $invoice = issueDraft('3000');
    issueNow($invoice, $this->emir)->assertSessionHasNoErrors();
    issueFrom('1000');
    $position = $invoice->refresh()->content()['lines'][0]['position'];
    issueDo($invoice, $this->emir, 'credit', ['lines' => [$position => '750'], 'reason' => 'First'])->assertSessionHasNoErrors();
    issueDo(Invoice::query()->where('kind', 'credit_note')->sole(), $this->emir, 'cancel', ['reason' => 'Wrong line'])->assertSessionHasNoErrors();
    issueDo($invoice, $this->emir, 'credit', ['lines' => [$position => '750'], 'reason' => 'Again'])->assertSessionHasNoErrors();
});

it('counts the tax of the country with the amount', function () {
    issueIn('DE', 'EUR');
    $domestic = issueClient(['tax_status' => 'domestic', 'country_code' => 'DE'], 'EUR');
    expect(issueNeeds($domestic, ['standard' => '500.00', 'reduced' => '378.51']))->toBe([100_001, true]);
    // The recipient owes the tax: with tax is without tax.
    $business = issueClient(['tax_status' => 'eu_business', 'country_code' => 'FR', 'vat_id' => 'FR99999999999'], 'EUR');
    expect(issueNeeds($business, ['standard' => '999.99']))->toBe([99_999, false])->and(issueNeeds($business, ['standard' => '1000.00']))->toBe([100_000, true]);
    issueIn('DE', 'EUR', 'small_business');
    expect(issueNeeds($domestic, ['standard' => '999.99']))->toBe([99_999, false])->and(issueNeeds($domestic, ['standard' => '1000.00']))->toBe([100_000, true]);
});

it('counts the sales tax of the United States', function () {
    issueIn('US', 'USD');
    app(SalesTaxes::class)->add(['state' => 'NY', 'level' => 'state', 'name' => 'New York', 'postal_codes' => null, 'rate_ppm' => 88_750, 'taxes_services' => false, 'valid_from' => '2026-01-01'], $this->amra);
    expect(issueNeeds(issueClient(['tax_status' => 'domestic', 'country_code' => 'US'], 'USD'), ['goods' => '918.49']))->toBe([100_001, true]);
});

it('counts a final invoice and its cancellation before the down payment is taken off', function () {
    config(['projektrack.down_payments' => ['BA' => ['registered']]]);
    issueFrom(null);
    $down = app(Invoices::class)->downPayment($this->client, null, 'BAM', ['standard' => 100_000], null, 100_000, 'Order 1', $this->emir);
    app(Invoices::class)->setFiscalReference($down, 'BF-1', null, $this->emir);
    issueNow($down, $this->emir)->assertSessionHasNoErrors();
    app(Invoices::class)->pay($down->refresh(), '2027-03-01', $down->gross_minor, null, $this->emir);
    $final = issueDraft('2000');
    app(Invoices::class)->takeOff($final, [$down->id], $this->emir);
    issueFrom('2000');
    $look = issueAsk($final->refresh(), $this->emir);
    expect($look->amount_minor)->toBe(234_000);
    issueAnswer($look, $this->amra)->assertSessionHasNoErrors();
    issueNow($final, $this->emir)->assertSessionHasNoErrors();
    expect($final->refresh()->gross_minor)->toBe(117_000);
    issueDo($final, $this->emir, 'cancel')->assertSessionHasErrors('second_look');
    expect(issueAsk($final, $this->emir, ['action' => 'cancel'])->amount_minor)->toBe(234_000);
});

it('needs a new yes when the bank, the address or VAT ID of the buyer, or the look changed', function (string $what) {
    $draft = issueDraft('1200');
    issueAnswer(issueAsk($draft, $this->emir), $this->amra)->assertSessionHasNoErrors();
    match ($what) {
        'bank' => app(Settings::class)->save('invoices', ['iban' => 'BA391290079401028494'], $this->amra, only: true),
        'address' => Address::query()->where('owner_id', $this->client)->update(['line1' => 'Ulica 99']),
        'vat id' => CompanyTaxProfile::query()->where('company_id', $this->client)->update(['vat_id' => '200000000025']),
        'look' => app(Invoices::class)->setLook($draft, app(DocumentLooks::class)->save(null, 'Studio', ['layout' => 'modern', 'color' => '#112233'], $this->amra)->id, $this->emir),
    };
    issueNow($draft->refresh(), $this->emir)->assertSessionHasErrors('second_look');
    expect($draft->refresh()->number)->toBeNull();
})->with(['bank', 'address', 'vat id', 'look']);

it('gives the number of the year in which it is issued, and none for a no', function () {
    $this->travelTo('2027-12-30 09:00:00');
    $late = issueDraft('1200');
    issueAnswer(issueAsk($late, $this->emir), $this->amra)->assertSessionHasNoErrors();
    $refused = issueDraft('1300');
    issueAnswer(issueAsk($refused, $this->emir), $this->amra, false, 'Wrong price')->assertSessionHasNoErrors();
    $small = issueDraft('100');
    issueNow($small, $this->emir)->assertSessionHasNoErrors();
    $this->travelTo('2028-01-03 09:00:00');
    issueNow($late, $this->emir)->assertSessionHasNoErrors();
    expect([$small->refresh()->series_period, $small->series_value])->toEqual(['2027', 1])->and([$late->refresh()->series_period, $late->series_value])->toEqual(['2028', 1])->and($refused->refresh()->number)->toBeNull();
});

it('needs a new yes for a down payment when the tax of the buyer is another one on the day of the issue', function () {
    config(['projektrack.down_payments' => ['BA' => ['registered']]]);
    $draft = app(Invoices::class)->downPayment($this->client, null, 'BAM', ['standard' => 200_000], 1_000_000, null, 'Order 1', $this->emir);
    app(Invoices::class)->setFiscalReference($draft, 'BF-2', null, $this->emir);
    CompanyTaxProfile::query()->where('company_id', $this->client)->update(['valid_to' => '2027-03-01']);
    Company::query()->findOrFail($this->client)->taxProfiles()->create(['tax_status' => 'non_eu_business', 'country_code' => 'CH', 'vat_id' => null, 'tax_number' => '1', 'valid_from' => '2027-03-02']);
    issueAnswer(issueAsk($draft, $this->emir), $this->amra)->assertSessionHasNoErrors();
    $this->travelTo('2027-03-02 09:00:00');
    expect(issuePage($draft, $this->emir)['looks']['answers'][0]['current'])->toBeFalse();
    issueNow($draft, $this->emir)->assertSessionHasErrors('second_look');
    expect($draft->refresh()->number)->toBeNull();
});

it('counts everybody who changed the draft as an author', function () {
    $draft = issueDraft('1200');
    app(Invoices::class)->setTexts($draft, 'Words', null, $this->tarik);
    app(Invoices::class)->setTexts($draft, 'Better words', null, $this->emir);
    issueAnswer(issueAsk($draft, $this->emir), $this->tarik)->assertSessionHasErrors('second_look');
});

it('asks the official service before the invoice is held for the yes', function () {
    issueIn('DE', 'EUR');
    config(['projektrack.einvoice_check_url' => 'http://validator.test:8081/']);
    $outside = DB::transactionLevel();
    $levels = [];
    Http::fake(function () use (&$levels) {
        $levels[] = DB::transactionLevel();

        return Http::response('<?xml version="1.0" encoding="UTF-8"?><rep:report xmlns:rep="http://www.xoev.de/de/validator/varl/1" valid="true"><rep:validationStepResult></rep:validationStepResult></rep:report>');
    });
    $draft = app(Invoices::class)->draft(issueClient(['tax_status' => 'domestic', 'country_code' => 'DE'], 'EUR', 'xrechnung_cii'), '2027-02-01', '2027-02-28', issueLines('2000'), $this->emir);
    $look = issueAsk($draft->refresh(), $this->emir);
    $levels = [];
    issueAnswer($look, $this->amra)->assertSessionHasNoErrors();
    expect($levels)->toBe([$outside]);
    issueNow($draft, $this->emir)->assertSessionHasNoErrors();
    expect($draft->refresh()->official_check)->toBe('passed');
});
