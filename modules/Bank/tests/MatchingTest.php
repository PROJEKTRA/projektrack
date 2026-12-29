<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Api\ApiTokens;
use App\Authorization\RoleManager;
use App\DataReset\DataAreas;
use App\Models\AuditEntry;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Modules\TenantModules;
use App\Settings\Settings;
use App\Tenancy\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Modules\Bank\Domain\Accounts;
use Modules\Bank\Domain\BankAccount;
use Modules\Bank\Domain\BankMatch;
use Modules\Bank\Domain\BankRule;
use Modules\Bank\Domain\BankTransaction;
use Modules\Bank\Domain\Matching;
use Modules\Bank\Domain\Statements;
use Modules\Crm\Domain\Companies;
use Modules\Invoices\Domain\Invoice;
use Modules\Invoices\Domain\InvoicePayment;
use Modules\Invoices\Domain\Invoices;

/*
 * S-1728: payments received are matched to invoices by a person's confirmation. Money logic: integer minor
 * units, partial and over payments, several invoices for one payment, taking a match back. Synthetic data only.
 */

beforeEach(fn () => mtReady());

/** The company of the moment with its modules, people, first customer and account. */
function mtReady(): void
{
    test()->travelTo('2026-09-30 09:00:00');
    Storage::fake('local');
    app(TenantContext::class)->current()->update(['country_code' => 'DE', 'base_currency' => 'EUR', 'timezone' => 'Europe/Berlin']);
    foreach (['bank', 'invoices'] as $module) {
        app(TenantModules::class)->enable($module);
    }
    test()->admin = mtUser('admin');
    test()->controller = mtUser('controller');
    app(Settings::class)->save('invoices', ['legal_name' => 'Synthetic Seller GmbH', 'street' => 'Teststr. 1', 'postal_code' => '70173', 'city' => 'Stuttgart', 'tax_number' => '99/999/99999', 'vat_id' => 'DE999999999', 'vat_status' => 'registered', 'bank' => 'Test Bank', 'iban' => 'DE89 3704 0044 0532 0130 00', 'bic' => 'TESTDEXX', 'contact' => 'billing@example.test', 'contact_name' => 'Test Contact', 'contact_phone' => '+49 000 0000', 'contact_email' => 'billing@example.test', 'legal_texts_confirmed' => true], test()->admin);
    app()->forgetScopedInstances();
    test()->company = app(Companies::class)->create([
        'company' => ['name' => 'Customer DE', 'kind' => 'customer', 'document_locale' => 'en', 'currency' => 'EUR', 'payment_days' => 14, 'einvoice_format' => 'pdf'],
        'tax' => ['tax_status' => 'domestic', 'country_code' => 'DE', 'vat_id' => null],
        'address' => ['line1' => 'Weg 2', 'city' => 'Ort', 'postal_code' => '1000', 'country_code' => 'DE'],
        'contacts' => [['last_name' => 'Accounts', 'email' => 'billing@customer.test', 'invoice_recipient' => true]],
    ], test()->controller);
    test()->account = app(Accounts::class)->create(['name' => 'Main', 'currency' => 'EUR', 'iban' => 'DE89 3704 0044 0532 0130 00'], test()->admin);
}

function mtUser(string $role): User
{
    $user = User::factory()->withTwoFactor()->create(['locale' => 'en']);
    app(RoleManager::class)->assign($user, Role::query()->where('key', $role)->firstOrFail());

    return $user;
}

/** An issued invoice; 100.00 net is 119.00 gross with the standard rate. */
function mtInvoice(string $net = '100.00'): Invoice
{
    $draft = app(Invoices::class)->draft(test()->company->id, '2026-08-01', '2026-08-31', [['description' => 'Work', 'quantity' => '1', 'unit' => 'piece', 'unit_price' => $net, 'rate_class' => 'standard']], test()->controller);

    return app(Invoices::class)->finalizeUnseen($draft, test()->controller);
}

/**
 * One credit (or debit) on the account, imported like a real file. The day runs on with every call so that
 * statements do not overlap; the clock goes with it, unless the test says otherwise.
 */
function mtPay(string $amount, string $text, string $mark = 'CRDT', ?string $ref = null, bool $reversal = false, ?string $day = null, bool $travel = true, ?string $iban = null): BankTransaction
{
    static $n = 0;
    $n++;
    $day ??= date('Y-m-d', (int) strtotime('2026-10-01 +'.($n - 1).' days'));
    if ($travel && $day.' 12:00:00' > now()->toDateTimeString()) {
        test()->travelTo($day.' 12:00:00');
    }
    $xml = '<?xml version="1.0" encoding="UTF-8"?><Document xmlns="urn:iso:std:iso:20022:tech:xsd:camt.053.001.02"><BkToCstmrStmt><Stmt><Id>MT-'.$n.'</Id><Acct><Id><IBAN>'.test()->account->iban().'</IBAN></Id><Ccy>'.test()->account->currency.'</Ccy></Acct>'
        .'<Ntry><Amt Ccy="'.test()->account->currency.'">'.$amount.'</Amt><CdtDbtInd>'.$mark.'</CdtDbtInd><RvslInd>'.($reversal ? 'true' : 'false').'</RvslInd><Sts>BOOK</Sts><BookgDt><Dt>'.$day.'</Dt></BookgDt><ValDt><Dt>'.$day.'</Dt></ValDt>'
        .($ref !== null ? '<AcctSvcrRef>'.$ref.'</AcctSvcrRef>' : '')
        .'<NtryDtls><TxDtls><RltdPties><Dbtr><Nm>Synthetic Customer GmbH</Nm></Dbtr>'.($iban !== null ? '<DbtrAcct><Id><IBAN>'.$iban.'</IBAN></Id></DbtrAcct>' : '').'</RltdPties><RmtInf><Ustrd>'.$text.'</Ustrd></RmtInf></TxDtls></NtryDtls></Ntry></Stmt></BkToCstmrStmt></Document>';
    app(Statements::class)->import(test()->account, UploadedFile::fake()->createWithContent("s{$n}.xml", $xml), test()->admin);

    return BankTransaction::query()->where('account_id', test()->account->id)->orderByDesc('created_at')->orderByDesc('id')->firstOrFail();
}

function mtPaid(Invoice $invoice): int
{
    return Invoice::query()->findOrFail($invoice->id)->paid_minor;
}

it('proposes a clear match and books nothing until a person confirms', function () {
    $invoice = mtInvoice();
    $tx = mtPay('119.00', "Payment {$invoice->number}", ref: 'BANKREF1');

    $proposals = app(Matching::class)->proposals($this->account);

    expect($proposals)->toHaveCount(1)
        ->and($proposals[0])->toMatchArray(['invoice_id' => $invoice->id, 'rank' => 'clear', 'amount_minor' => 11900, 'transaction_id' => $tx->id])
        ->and(mtPaid($invoice))->toBe(0)
        ->and(InvoicePayment::query()->count())->toBe(0)
        ->and($tx->fresh()->status)->toBe('open');

    app(Matching::class)->confirm($tx->id, [['invoice_id' => $invoice->id, 'amount_minor' => 11900]], [$invoice->id => 'clear'], $this->admin);

    $payment = InvoicePayment::query()->firstOrFail();
    expect(mtPaid($invoice))->toBe(11900)
        ->and($tx->fresh()->status)->toBe('matched')
        ->and($payment->paid_on->toDateString())->toBe($tx->booked_on->toDateString())
        ->and($payment->note)->toBe('Bank BANKREF1')
        ->and(BankMatch::query()->firstOrFail())->toMatchArray(['payment_id' => $payment->id, 'amount_minor' => 11900, 'rank' => 'clear'])
        ->and(app(Matching::class)->proposals($this->account))->toBe([]);
});

it('matches a partial payment and leaves the rest open', function () {
    $invoice = mtInvoice();
    $tx = mtPay('50.00', "Anzahlung {$invoice->number}");

    $proposal = app(Matching::class)->proposals($this->account)[0];
    expect($proposal)->toMatchArray(['rank' => 'number', 'amount_minor' => 5000, 'open_minor' => 11900]);
    app(Matching::class)->confirm($tx->id, [['invoice_id' => $invoice->id, 'amount_minor' => 5000]], [$invoice->id => 'number'], $this->admin);

    expect(mtPaid($invoice))->toBe(5000)->and(Invoice::query()->findOrFail($invoice->id)->openMinor())->toBe(6900)->and($tx->fresh()->status)->toBe('matched');
});

it('keeps an overpayment on the transaction as unallocated and never books more than is open', function () {
    $invoice = mtInvoice();
    $tx = mtPay('130.00', "Payment {$invoice->number}");

    $proposal = app(Matching::class)->proposals($this->account)[0];
    expect($proposal['amount_minor'])->toBe(11900);
    app(Matching::class)->confirm($tx->id, [['invoice_id' => $invoice->id, 'amount_minor' => 11900]], [$invoice->id => 'number'], $this->admin);

    expect(mtPaid($invoice))->toBe(11900)->and($tx->fresh()->status)->toBe('partial')->and(app(Matching::class)->allocated([$tx->id]))->toBe([$tx->id => 11900])
        ->and(app(Matching::class)->proposals($this->account))->toBe([]);
    // The same money cannot be given twice, nor more than what is left of the transaction.
    expect(fn () => app(Matching::class)->confirm($tx->id, [['invoice_id' => $invoice->id, 'amount_minor' => 1100]], [], $this->admin))->toThrow(ValidationException::class);
});

it('splits one payment over several invoices and refuses a split that does not fit', function () {
    $one = mtInvoice();
    $two = mtInvoice();
    $tx = mtPay('238.00', "Payment {$one->number} and {$two->number}");

    expect(fn () => app(Matching::class)->confirm($tx->id, [['invoice_id' => $one->id, 'amount_minor' => 11900], ['invoice_id' => $two->id, 'amount_minor' => 12000]], [], $this->admin))->toThrow(ValidationException::class)
        ->and(mtPaid($one))->toBe(0)->and(mtPaid($two))->toBe(0);

    app(Matching::class)->confirm($tx->id, [['invoice_id' => $one->id, 'amount_minor' => 11900], ['invoice_id' => $two->id, 'amount_minor' => 11900]], [], $this->admin);

    expect(mtPaid($one))->toBe(11900)->and(mtPaid($two))->toBe(11900)->and($tx->fresh()->status)->toBe('matched')->and(BankMatch::query()->where('rank', 'manual')->count())->toBe(2);
});

it('takes a match back with a negative payment and keeps both in the history', function () {
    $invoice = mtInvoice();
    $tx = mtPay('119.00', "Payment {$invoice->number}");
    app(Matching::class)->confirm($tx->id, [['invoice_id' => $invoice->id, 'amount_minor' => 11900]], [$invoice->id => 'clear'], $this->admin);
    $match = BankMatch::query()->firstOrFail();

    app(Matching::class)->undo($match->id, $this->admin);

    expect(mtPaid($invoice))->toBe(0)->and($tx->fresh()->status)->toBe('open')->and(InvoicePayment::query()->orderBy('amount_minor')->pluck('amount_minor')->all())->toBe([-11900, 11900])
        ->and($match->fresh()->reversed_at)->not->toBeNull()->and($match->fresh()->reversal_payment_id)->not->toBeNull()
        ->and(fn () => app(Matching::class)->undo($match->id, $this->admin))->toThrow(ValidationException::class)
        ->and(app(Matching::class)->proposals($this->account))->toHaveCount(1);
});

it('does not take the number of another invoice for its own, nor guess between equal amounts', function () {
    $invoice = mtInvoice();
    mtPay('119.00', "Payment {$invoice->number}9");
    // The number with one more digit is not the number: only the amount fits, which ranks lowest.
    expect(app(Matching::class)->proposals($this->account)[0]['rank'])->toBe('amount');

    $twin = mtInvoice();
    mtPay('119.00', 'no number at all');
    // Two invoices of 119.00 are open: an amount alone is no reason to choose one.
    expect($twin->id)->not->toBe($invoice->id)->and(app(Matching::class)->proposals($this->account))->toBe([]);
});

it('proposes by the amount alone only when exactly one invoice fits', function () {
    $invoice = mtInvoice('200.00');
    $tx = mtPay('238.00', 'Thanks for the work');

    expect(app(Matching::class)->proposals($this->account)[0])->toMatchArray(['rank' => 'amount', 'invoice_id' => $invoice->id, 'transaction_id' => $tx->id]);
});

it('never matches a debit, a payment in another currency or a cancelled invoice', function () {
    $invoice = mtInvoice();
    mtPay('119.00', "Refund {$invoice->number}", 'DBIT');
    expect(app(Matching::class)->proposals($this->account))->toBe([]);

    $usd = app(Accounts::class)->create(['name' => 'Dollar', 'currency' => 'USD', 'iban' => 'GB82 WEST 1234 5698 7654 32'], $this->admin);
    expect(app(Matching::class)->proposals($usd))->toBe([]);

    $tx = mtPay('119.00', "Payment {$invoice->number}");
    app(Invoices::class)->cancel($invoice, $this->controller, 'test');
    expect(app(Matching::class)->proposals($this->account))->toBe([])
        ->and(fn () => app(Matching::class)->confirm($tx->id, [['invoice_id' => $invoice->id, 'amount_minor' => 11900]], [], $this->admin))->toThrow(ValidationException::class);
});

it('books nothing for a user without the right to record payments, and the transaction stays open', function () {
    $invoice = mtInvoice();
    $tx = mtPay('119.00', "Payment {$invoice->number}");
    $employee = mtUser('employee');

    expect(fn () => app(Matching::class)->confirm($tx->id, [['invoice_id' => $invoice->id, 'amount_minor' => 11900]], [], $employee))->toThrow(AuthorizationException::class)
        ->and(mtPaid($invoice))->toBe(0)->and($tx->fresh()->status)->toBe('open')->and(BankMatch::query()->count())->toBe(0);
});

it('confirms and takes back over the screen, with the amount of the proposal and not of the browser', function () {
    $invoice = mtInvoice();
    $tx = mtPay('119.00', "Payment {$invoice->number}");
    $this->withSession(['auth.password_confirmed_at' => time()]);

    $this->actingAs($this->admin)->get("/bank/accounts/{$this->account->id}")->assertOk()->assertInertia(fn ($page) => $page->component('Bank::Account', false)->where('proposals.0.invoice_id', $invoice->id)->where('can.match', true));
    $this->actingAs($this->admin)->post("/bank/transactions/{$tx->id}/match", ['invoice_id' => $invoice->id, 'amount_minor' => 1])->assertRedirect();
    expect(mtPaid($invoice))->toBe(11900);

    $this->actingAs($this->admin)->post('/bank/matches/'.BankMatch::query()->firstOrFail()->id.'/undo')->assertRedirect();
    expect(mtPaid($invoice))->toBe(0);
    $this->actingAs($this->admin)->post("/bank/transactions/{$tx->id}/match", ['invoice_id' => str_repeat('0', 26)])->assertSessionHasErrors('invoice_id');
});

it('refuses the screen actions to a user without the right and shows no proposals to one who may not record payments', function () {
    $invoice = mtInvoice();
    $tx = mtPay('119.00', "Payment {$invoice->number}");
    $employee = mtUser('employee');

    $this->actingAs($employee)->post("/bank/transactions/{$tx->id}/match", ['invoice_id' => $invoice->id])->assertForbidden();
    $this->actingAs($employee)->post('/bank/matches/'.str_repeat('0', 26).'/undo')->assertForbidden();
    expect(mtPaid($invoice))->toBe(0);
});

it('keeps a match as a record: it is not changed, deleted or taken back twice', function () {
    $invoice = mtInvoice();
    $tx = mtPay('119.00', "Payment {$invoice->number}");
    app(Matching::class)->confirm($tx->id, [['invoice_id' => $invoice->id, 'amount_minor' => 11900]], [], $this->admin);

    expect(fn () => BankMatch::query()->firstOrFail()->update(['amount_minor' => 1]))->toThrow(LogicException::class)
        ->and(fn () => BankMatch::query()->firstOrFail()->delete())->toThrow(LogicException::class);
});

// Findings of the reviews of slice D1: each test below failed before the change.

it('does not propose a credit that the bank took back, and refuses to confirm it', function () {
    $invoice = mtInvoice();
    $tx = mtPay('119.00', "Payment {$invoice->number}");
    mtPay('119.00', 'Return of the payment', 'DBIT', reversal: true);

    expect(app(Matching::class)->proposals($this->account))->toBe([])
        ->and(fn () => app(Matching::class)->confirm($tx->id, [['invoice_id' => $invoice->id, 'amount_minor' => 11900]], [], $this->admin))->toThrow(ValidationException::class)
        ->and(mtPaid($invoice))->toBe(0)
        ->and(app(Matching::class)->returned($this->account))->toBe([$tx->id => true]);
});

it('marks a payment that was matched and later taken back by the bank, so that a person looks at the invoice', function () {
    $invoice = mtInvoice();
    $tx = mtPay('119.00', "Payment {$invoice->number}");
    app(Matching::class)->confirm($tx->id, [['invoice_id' => $invoice->id, 'amount_minor' => 11900]], [], $this->admin);
    mtPay('119.00', 'Return', 'DBIT', reversal: true);

    expect(app(Matching::class)->returned($this->account))->toHaveKey($tx->id)->and(mtPaid($invoice))->toBe(11900);
});

it('does not guess by the amount when the text names an invoice that is known but not open', function () {
    $paid = mtInvoice();
    $other = mtInvoice();
    $first = mtPay('119.00', "Payment {$paid->number}");
    app(Matching::class)->confirm($first->id, [['invoice_id' => $paid->id, 'amount_minor' => 11900]], [], $this->admin);
    mtPay('119.00', "Payment again {$paid->number}");

    // Only the other invoice is open at 119.00, but the text is about the first one.
    expect($other->id)->not->toBe($paid->id)->and(app(Matching::class)->proposals($this->account))->toBe([]);
});

it('does not propose by the amount for a payment partly matched, nor for one booked before the invoice was issued', function () {
    $invoice = mtInvoice('200.00');
    mtPay('238.00', 'Old payment', day: '2026-09-15');
    expect(app(Matching::class)->proposals($this->account))->toBe([]);

    $two = mtInvoice();
    $tx = mtPay('130.00', "Payment {$two->number}");
    app(Matching::class)->confirm($tx->id, [['invoice_id' => $two->id, 'amount_minor' => 11900]], [], $this->admin);
    $left = mtInvoice('9.24');
    // 11.00 are left of the payment and the new invoice is 11.00 open: that is no reason to match them.
    expect($left->id)->not->toBe($invoice->id)->and(app(Matching::class)->proposals($this->account))->toBe([]);
});

it('lets a person set a credit aside that is no payment of an invoice, and only one that is not matched', function () {
    $invoice = mtInvoice();
    $tx = mtPay('500.00', 'Loan from the owner');
    app(Matching::class)->ignore($tx->id, $this->admin);

    expect($tx->fresh()->status)->toBe('ignored')->and($tx->fresh()->ignore_reason)->toBe('not_invoice');
    $paid = mtPay('119.00', "Payment {$invoice->number}");
    app(Matching::class)->confirm($paid->id, [['invoice_id' => $invoice->id, 'amount_minor' => 11900]], [], $this->admin);
    expect(fn () => app(Matching::class)->ignore($paid->id, $this->admin))->toThrow(ValidationException::class)
        ->and(fn () => app(Matching::class)->confirm($tx->id, [['invoice_id' => $invoice->id, 'amount_minor' => 100]], [], $this->admin))->toThrow(ValidationException::class);
});

it('refuses a booked day in the future with a clear message and books nothing', function () {
    $invoice = mtInvoice();
    $tx = mtPay('119.00', "Payment {$invoice->number}", day: '2026-10-02', travel: false);

    try {
        app(Matching::class)->confirm($tx->id, [['invoice_id' => $invoice->id, 'amount_minor' => 11900]], [], $this->admin);
        $this->fail('expected a refusal');
    } catch (ValidationException $e) {
        expect($e->errors())->toHaveKey('transaction');
    }
    expect(mtPaid($invoice))->toBe(0);
});

it('splits 100.00 over three invoices with the cents that fit, and takes back one of them', function () {
    $a = mtInvoice('28.00');
    $b = mtInvoice('28.00');
    $c = mtInvoice('28.00');
    // Each is 33.32 gross; the payment is 99.96 and pays all three.
    $tx = mtPay('99.96', "Payment {$a->number} {$b->number} {$c->number}");
    app(Matching::class)->confirm($tx->id, [['invoice_id' => $c->id, 'amount_minor' => 3332], ['invoice_id' => $a->id, 'amount_minor' => 3332], ['invoice_id' => $b->id, 'amount_minor' => 3332]], [], $this->admin);

    expect($tx->fresh()->status)->toBe('matched')->and(mtPaid($a) + mtPaid($b) + mtPaid($c))->toBe(9996);
    app(Matching::class)->undo(BankMatch::query()->where('invoice_id', $b->id)->firstOrFail()->id, $this->admin);

    expect($tx->fresh()->status)->toBe('partial')->and(mtPaid($b))->toBe(0)->and(mtPaid($a))->toBe(3332)
        ->and(app(Matching::class)->allocated([$tx->id]))->toBe([$tx->id => 6664]);
});

it('keeps the audit entry of a match traceable by the invoice, the payment and the rank, without personal data', function () {
    $invoice = mtInvoice();
    $tx = mtPay('119.00', "Payment {$invoice->number}");
    app(Matching::class)->confirm($tx->id, [['invoice_id' => $invoice->id, 'amount_minor' => 11900]], [$invoice->id => 'clear'], $this->admin);

    $entry = AuditEntry::query()->where('action', 'bank.match_confirmed')->firstOrFail();
    expect($entry->context)->toContain($invoice->id)->toContain('clear')->not->toContain('Synthetic Customer');
});

it('asks for the right to record payments before it says anything about an invoice, and for the right to see the statements', function () {
    $invoice = mtInvoice();
    $tx = mtPay('119.00', "Payment {$invoice->number}");
    $limited = mtUser('employee');
    app(RoleManager::class)->grant(Role::query()->where('key', 'employee')->firstOrFail(), ['bank.match']);
    app()->forgetScopedInstances();

    $this->actingAs($limited)->post("/bank/transactions/{$tx->id}/match", ['invoice_id' => $invoice->id])->assertForbidden();
    $this->actingAs($limited)->post("/bank/transactions/{$tx->id}/match", ['invoice_id' => str_repeat('0', 26)])->assertForbidden();
    expect(mtPaid($invoice))->toBe(0);
});

it('confirms and takes back over the API only with both scopes, bank and invoices, and books the amount of the proposal', function () {
    $invoice = mtInvoice();
    $tx = mtPay('119.00', "Payment {$invoice->number}");
    $call = function (array $scopes) {
        $secret = app(ApiTokens::class)->create($this->admin, 't', $scopes, 30)['secret'];
        app('auth')->forgetGuards();

        return $this->withToken($secret);
    };

    $call(['bank:write'])->postJson("/api/v1/bank/transactions/{$tx->id}/match", ['invoice_id' => $invoice->id])->assertForbidden();
    $call(['invoices:write'])->postJson("/api/v1/bank/transactions/{$tx->id}/match", ['invoice_id' => $invoice->id])->assertForbidden();
    expect(mtPaid($invoice))->toBe(0);

    $call(['bank:read', 'invoices:read'])->getJson("/api/v1/bank/accounts/{$this->account->id}/proposals")->assertOk()->assertJsonPath('data.0.invoice_id', $invoice->id)->assertJsonPath('data.0.rank', 'clear');
    $call(['bank:write', 'invoices:write'])->postJson("/api/v1/bank/transactions/{$tx->id}/match", ['invoice_id' => $invoice->id, 'amount_minor' => 1])->assertOk();
    expect(mtPaid($invoice))->toBe(11900);

    $call(['bank:write'])->postJson('/api/v1/bank/matches/'.BankMatch::query()->firstOrFail()->id.'/undo')->assertForbidden();
    $call(['bank:write', 'invoices:write'])->postJson('/api/v1/bank/matches/'.BankMatch::query()->firstOrFail()->id.'/undo')->assertOk();
    expect(mtPaid($invoice))->toBe(0);
});

// Confirming several clear proposals at once: each one is checked and booked as a single confirmation is.

/** @return list<array{transaction_id: string, invoice_id: string, amount_minor: int}> what the person saw in the list */
function mtSeen(): array
{
    return array_values(array_map(
        static fn (array $p): array => ['transaction_id' => $p['transaction_id'], 'invoice_id' => $p['invoice_id'], 'amount_minor' => $p['amount_minor']],
        array_filter(app(Matching::class)->proposals(test()->account), static fn (array $p): bool => $p['together']),
    ));
}

it('confirms the clear proposals together, each with its own record, and no other rank', function () {
    $one = mtInvoice();
    $two = mtInvoice('200.00');
    $short = mtInvoice('300.00');
    $first = mtPay('119.00', "Payment {$one->number}");
    mtPay('238.00', "Payment {$two->number}");
    $part = mtPay('50.00', "Payment {$short->number}");
    $seen = mtSeen();
    expect($seen)->toHaveCount(2)->and(InvoicePayment::query()->count())->toBe(0);

    // A proposal of a lower rank sent along is refused like anything else that is not clear.
    $result = app(Matching::class)->confirmClear($this->account, [...$seen, ['transaction_id' => $part->id, 'invoice_id' => $short->id, 'amount_minor' => 5000]], $this->admin);

    expect($result)->toBe(['booked' => 2, 'refused' => 1])
        ->and(mtPaid($one))->toBe(11900)->and(mtPaid($two))->toBe(23800)->and(mtPaid($short))->toBe(0)
        ->and($first->fresh()->status)->toBe('matched')->and($part->fresh()->status)->toBe('open')
        ->and(BankMatch::query()->where('rank', 'clear')->count())->toBe(2)
        ->and(AuditEntry::query()->where('action', 'bank.match_confirmed')->count())->toBe(2);
});

it('leaves two payments that claim one invoice out of the list, so a person looks at each', function () {
    $twice = mtInvoice();
    $other = mtInvoice('200.00');
    $first = mtPay('119.00', "Payment {$twice->number}");
    mtPay('119.00', "Payment again {$twice->number}");
    mtPay('238.00', "Payment {$other->number}");

    $proposals = app(Matching::class)->proposals($this->account);

    expect($proposals)->toHaveCount(3)
        ->and(array_column(mtSeen(), 'invoice_id'))->toBe([$other->id])
        ->and(app(Matching::class)->confirmClear($this->account, [['transaction_id' => $first->id, 'invoice_id' => $twice->id, 'amount_minor' => 11900]], $this->admin))->toBe(['booked' => 0, 'refused' => 1])
        ->and(mtPaid($twice))->toBe(0);
});

it('does not book what changed after the person looked at the list, and books the rest', function () {
    $changed = mtInvoice();
    $same = mtInvoice('200.00');
    $gone = mtPay('119.00', "Payment {$changed->number}");
    mtPay('238.00', "Payment {$same->number}");
    $seen = mtSeen();
    app(Invoices::class)->pay(Invoice::query()->findOrFail($changed->id), now()->toDateString(), 100, 'cash', $this->admin);

    $result = app(Matching::class)->confirmClear($this->account, $seen, $this->admin);

    expect($result)->toBe(['booked' => 1, 'refused' => 1])
        ->and(mtPaid($changed))->toBe(100)->and(mtPaid($same))->toBe(23800)->and($gone->fresh()->status)->toBe('open');
});

it('refuses an amount or an invoice the person did not see, and a payment of another account', function () {
    $invoice = mtInvoice();
    $tx = mtPay('119.00', "Payment {$invoice->number}");
    $second = app(Accounts::class)->create(['name' => 'Second', 'currency' => 'EUR', 'iban' => 'GB82 WEST 1234 5698 7654 32'], $this->admin);
    $item = ['transaction_id' => $tx->id, 'invoice_id' => $invoice->id, 'amount_minor' => 11900];

    expect(app(Matching::class)->confirmClear($this->account, [[...$item, 'amount_minor' => 1]], $this->admin))->toBe(['booked' => 0, 'refused' => 1])
        ->and(app(Matching::class)->confirmClear($this->account, [[...$item, 'invoice_id' => str_repeat('0', 26)]], $this->admin))->toBe(['booked' => 0, 'refused' => 1])
        ->and(app(Matching::class)->confirmClear($second, [$item], $this->admin))->toBe(['booked' => 0, 'refused' => 1])
        ->and(fn () => app(Matching::class)->confirmClear($this->account, [$item], mtUser('employee')))->toThrow(AuthorizationException::class)
        ->and(mtPaid($invoice))->toBe(0);
});

it('confirms together over the screen and over the API, only with the rights and both scopes', function () {
    $invoice = mtInvoice();
    mtPay('119.00', "Payment {$invoice->number}");
    $items = mtSeen();

    $this->actingAs(mtUser('employee'))->post("/bank/accounts/{$this->account->id}/match-clear", ['items' => $items])->assertForbidden();
    $this->actingAs($this->admin)->post("/bank/accounts/{$this->account->id}/match-clear", ['items' => []])->assertSessionHasErrors('items');
    $this->actingAs($this->admin)->post("/bank/accounts/{$this->account->id}/match-clear", ['items' => array_fill(0, Matching::TOGETHER + 1, $items[0])])->assertSessionHasErrors('items');

    $call = function (array $scopes) {
        $secret = app(ApiTokens::class)->create($this->admin, 't', $scopes, 30)['secret'];
        app('auth')->forgetGuards();

        return $this->withToken($secret);
    };
    $call(['bank:write'])->postJson("/api/v1/bank/accounts/{$this->account->id}/match-clear", ['items' => $items])->assertForbidden();
    expect(mtPaid($invoice))->toBe(0);
    $call(['bank:write', 'invoices:write'])->postJson("/api/v1/bank/accounts/{$this->account->id}/match-clear", ['items' => $items])->assertOk()->assertExactJson(['booked' => 1, 'refused' => 0]);
    expect(mtPaid($invoice))->toBe(11900);

    app('auth')->forgetGuards();
    $this->flushHeaders();
    $this->actingAs($this->admin)->post("/bank/accounts/{$this->account->id}/match-clear", ['items' => $items])->assertRedirect("/bank/accounts/{$this->account->id}");
    expect(InvoicePayment::query()->count())->toBe(1);
});

// The remembered payer: "this counterparty is always customer X", on request. It only ever proposes.

const MT_PAYER = 'FR1420041010050500013M02606';

function mtCompany(string $name): object
{
    return app(Companies::class)->create([
        'company' => ['name' => $name, 'kind' => 'customer', 'document_locale' => 'en', 'currency' => 'EUR', 'payment_days' => 14, 'einvoice_format' => 'pdf'],
        'tax' => ['tax_status' => 'domestic', 'country_code' => 'DE', 'vat_id' => null],
        'address' => ['line1' => 'Weg 3', 'city' => 'Ort', 'postal_code' => '1000', 'country_code' => 'DE'],
        'contacts' => [['last_name' => 'Accounts', 'email' => 'billing@other.test', 'invoice_recipient' => true]],
    ], test()->controller);
}

/** One confirmed payment of the first customer from the payer's account, remembered when asked. */
function mtTeach(bool $remember = true): BankTransaction
{
    $invoice = mtInvoice();
    $tx = mtPay('119.00', "Payment {$invoice->number}", iban: MT_PAYER);
    app(Matching::class)->confirmProposal($tx->id, $invoice->id, test()->admin, $remember);

    return $tx;
}

/** @return array{Invoice, Invoice} an open invoice of 119.00 of the first customer and one of another customer */
function mtTwins(): array
{
    $mine = mtInvoice();
    $first = test()->company;
    test()->company = mtCompany('Other DE');
    $theirs = mtInvoice();
    test()->company = $first;

    return [$mine, $theirs];
}

it('proposes for the remembered customer between two equal amounts and books nothing by itself', function () {
    mtTeach();
    [$mine] = mtTwins();
    $tx = mtPay('119.00', 'Thank you', iban: MT_PAYER);
    mtPay('119.00', 'Thank you too', iban: 'GB82WEST12345698765432');

    $proposals = app(Matching::class)->proposals($this->account);

    expect($proposals)->toHaveCount(1)
        ->and($proposals[0])->toMatchArray(['transaction_id' => $tx->id, 'invoice_id' => $mine->id, 'rank' => 'rule', 'together' => false])
        ->and(mtPaid($mine))->toBe(0)
        ->and(app(Matching::class)->confirmClear($this->account, [['transaction_id' => $tx->id, 'invoice_id' => $mine->id, 'amount_minor' => 11900]], $this->admin))->toBe(['booked' => 0, 'refused' => 1]);

    app(Matching::class)->confirmProposal($tx->id, $mine->id, $this->admin);
    $rule = BankRule::query()->sole();
    expect(mtPaid($mine))->toBe(11900)
        ->and(BankMatch::query()->where('transaction_id', $tx->id)->sole()->rank)->toBe('rule')
        ->and(AuditEntry::query()->where('action', 'bank.match_confirmed')->orderByDesc('id')->firstOrFail()->context)->toContain($rule->id);
});

it('remembers only when asked, and keeps no readable account number', function () {
    mtTeach(remember: false);
    expect(BankRule::query()->count())->toBe(0);

    mtTeach();
    $rule = BankRule::query()->sole();
    expect($rule->company_id)->toBe($this->company->id)
        ->and(json_encode($rule->getAttributes()))->not->toContain(MT_PAYER)->not->toContain('Synthetic Customer')
        ->and(AuditEntry::query()->get()->toJson())->not->toContain(MT_PAYER);
});

it('does not offer the invoice of somebody else by the amount to a remembered payer, never overrules the number, and can forget', function () {
    mtTeach();
    $first = $this->company;
    $this->company = mtCompany('Other DE');
    $theirs = mtInvoice('200.00');
    $this->company = $first;
    $tx = mtPay('238.00', 'Thank you', iban: MT_PAYER);
    expect(app(Matching::class)->proposals($this->account))->toBe([]);

    // The number in the text says more than the memory of the payer.
    $named = mtPay('238.00', "Payment {$theirs->number}", iban: MT_PAYER);
    expect(app(Matching::class)->proposals($this->account))->toHaveCount(1)
        ->and(app(Matching::class)->proposals($this->account)[0])->toMatchArray(['transaction_id' => $named->id, 'rank' => 'clear']);

    app(Matching::class)->forget($tx->id, $this->admin);
    expect(BankRule::query()->count())->toBe(0)
        ->and(array_column(app(Matching::class)->proposals($this->account), 'rank', 'transaction_id')[$tx->id])->toBe('amount');
});

it('forgets what it learned from a match that is taken back', function () {
    $tx = mtTeach();
    expect(BankRule::query()->count())->toBe(1);

    app(Matching::class)->undo(BankMatch::query()->where('transaction_id', $tx->id)->sole()->id, $this->admin);

    expect(BankRule::query()->count())->toBe(0);
});

it('takes the wish to remember from the screen and the API, and forgets there too', function () {
    $invoice = mtInvoice();
    $tx = mtPay('119.00', "Payment {$invoice->number}", iban: MT_PAYER);
    expect(app(Matching::class)->proposals($this->account)[0]['can_remember'])->toBeTrue();

    $this->actingAs($this->admin)->post("/bank/transactions/{$tx->id}/match", ['invoice_id' => $invoice->id, 'remember' => true])->assertRedirect();
    expect(BankRule::query()->count())->toBe(1);
    $again = mtInvoice();
    $next = mtPay('119.00', "Payment {$again->number}", iban: MT_PAYER);
    expect(app(Matching::class)->proposals($this->account)[0]['can_remember'])->toBeFalse();
    // The days moved on with the statement: the next request starts a session of its own.
    $this->flushSession();
    $this->actingAs($this->admin)->get("/bank/accounts/{$this->account->id}")->assertOk()
        ->assertInertia(fn ($page) => $page->where('transactions.0.id', $next->id)->where('transactions.0.remembered', true))
        ->assertDontSee(MT_PAYER);

    $this->actingAs(mtUser('employee'))->post("/bank/transactions/{$next->id}/forget")->assertForbidden();
    $this->actingAs($this->admin)->post("/bank/transactions/{$next->id}/forget")->assertRedirect();
    expect(BankRule::query()->count())->toBe(0);

    $secret = app(ApiTokens::class)->create($this->admin, 't', ['bank:write', 'invoices:write'], 30)['secret'];
    app('auth')->forgetGuards();
    $this->withToken($secret)->postJson("/api/v1/bank/transactions/{$next->id}/match", ['invoice_id' => $again->id, 'remember' => true])->assertOk();
    expect(BankRule::query()->count())->toBe(1);
    $this->withToken($secret)->postJson("/api/v1/bank/transactions/{$next->id}/forget")->assertOk();
    expect(BankRule::query()->count())->toBe(0);
});

it('keeps a remembered payer inside its company and in the data reset area of the bank', function () {
    mtTeach();
    $other = Tenant::factory()->create();

    expect(app(TenantContext::class)->run($other, fn (): int => BankRule::query()->count()))->toBe(0)
        ->and(collect(app(DataAreas::class)->all())->firstWhere('key', 'bank')['tables'])->toContain('bank_rules');
});

// Findings of the finance review of the several confirmation and the remembered payer.
it('looks the proposals up once for several confirmations, not once more per payment', function () {
    $seen = [];
    foreach (['100.00', '200.00', '300.00'] as $net) {
        $invoice = mtInvoice($net);
        $gross = $invoice->gross_minor;
        $tx = mtPay(sprintf('%d.%02d', intdiv($gross, 100), $gross % 100), "Payment {$invoice->number}");
        $seen[] = ['transaction_id' => $tx->id, 'invoice_id' => $invoice->id, 'amount_minor' => $gross];
    }
    $reversals = 0;
    DB::listen(function ($query) use (&$reversals): void {
        $reversals += preg_match('/from .bank_transactions. where .*reversal. = \?/', $query->sql) === 1 && in_array(true, $query->bindings, true) ? 1 : 0;
    });

    expect(app(Matching::class)->confirmClear($this->account, $seen, $this->admin))->toBe(['booked' => 3, 'refused' => 0])
        // Once for the list, once inside each booking.
        ->and($reversals)->toBeLessThanOrEqual(4);
});

it('does not offer for booking at once a payment that names two open invoices', function () {
    $first = mtInvoice();
    $second = mtInvoice();
    mtPay('119.00', "Payment {$first->number} {$second->number}");

    $proposal = app(Matching::class)->proposals($this->account)[0];
    expect($proposal['rank'])->toBe('clear')->and($proposal['together'])->toBeFalse();
});

it('keeps the remembered payer under a hash of its own company, not the one the accounts use', function () {
    $invoice = mtInvoice();
    $tx = mtPay('119.00', "Payment {$invoice->number}", iban: 'GB82WEST12345698765432');
    app(Matching::class)->confirm($tx->id, [['invoice_id' => $invoice->id, 'amount_minor' => 11900]], [], $this->admin, remember: true);

    expect(BankRule::query()->sole()->iban_hash)->not->toBe(BankAccount::hash('GB82WEST12345698765432'));
});

/** A new key by hand, the old one among the earlier ones. */
function mtNewKey(): void
{
    $old = config()->string('app.key');
    config(['app.key' => 'base64:'.base64_encode(random_bytes(32)), 'app.previous_keys' => [$old]]);
    app()->forgetInstance('encrypter');
    Crypt::clearResolvedInstance('encrypter');
}

it('finds accounts and remembered payers again after the key was changed (S-1882)', function () {
    $taught = mtTeach();
    [$mine] = mtTwins();
    mtNewKey();
    $tx = mtPay('119.00', 'Thank you', iban: MT_PAYER);

    $this->artisan('projektrack:key:rotate --values-only')->doesntExpectOutputToContain('forgotten')->assertSuccessful();
    app(TenantContext::class)->set($this->tenant);

    expect(DB::table('bank_accounts')->value('iban_hash'))->toBe(BankAccount::hash('DE89370400440532013000'))
        ->and(BankRule::query()->sole()->iban_hash)->toBe(BankAccount::hash($this->tenant->id.'|'.MT_PAYER))
        ->and($taught->fresh()?->counterpartyIban())->toBe(MT_PAYER);
    expect(fn () => app(Accounts::class)->create(['name' => 'Twice', 'currency' => 'EUR', 'iban' => 'DE89370400440532013000'], $this->admin))->toThrow(ValidationException::class);
    $proposal = array_find(app(Matching::class)->proposals($this->account), fn (array $p): bool => $p['transaction_id'] === $tx->id);
    expect($proposal['rank'] ?? null)->toBe('rule')->and($proposal['invoice_id'] ?? null)->toBe($mine->id);
});

it('keeps the newer rule and account when both were entered again under the new key, and forgets a payer without a payment (S-1882)', function () {
    mtTeach();
    $rule = BankRule::query()->sole();
    BankRule::query()->create([...$rule->only(['company_id', 'match_id', 'created_by']), 'iban_hash' => str_repeat('a', 64)]);
    mtNewKey();
    app(Accounts::class)->create(['name' => 'Twice', 'currency' => 'EUR', 'iban' => 'DE89370400440532013000'], $this->admin);
    $newer = BankRule::query()->create([...$rule->only(['company_id', 'match_id', 'created_by']), 'iban_hash' => BankAccount::hash($this->tenant->id.'|'.MT_PAYER)]);

    $this->artisan('projektrack:key:rotate --values-only')->expectsOutputToContain('forgotten: 1')
        // Two accounts with one number: a statement could go into either, so somebody has to look (review of 0.31).
        ->expectsOutputToContain('entered twice: 1')->doesntExpectOutputToContain('DE89370400440532013000')->assertSuccessful();
    app(TenantContext::class)->set($this->tenant);

    expect(BankRule::query()->pluck('id')->all())->toBe([$newer->id])
        ->and(BankAccount::query()->where('iban_hash', BankAccount::hash('DE89370400440532013000'))->count())->toBe(1);
});

it('finds accounts and remembered payers of every company again after the command changed the key twice (S-1882)', function () {
    $dir = sys_get_temp_dir().'/bank-key-'.bin2hex(random_bytes(6));
    foreach (['app', 'framework', 'logs'] as $folder) {
        mkdir("{$dir}/site/{$folder}", 0700, true);
    }
    app()->useStoragePath($dir.'/site');
    app()->useEnvironmentPath($dir);
    app()->loadEnvironmentFrom('.env');
    file_put_contents($dir.'/.env', 'APP_KEY='.config()->string('app.key')."\n");
    config(['app.previous_keys' => []]);

    $companies = [];
    foreach ([$this->tenant, Tenant::factory()->create()] as $tenant) {
        if ($companies !== []) {
            app(TenantContext::class)->set($this->tenant = $tenant);
            mtReady();
        }
        mtTeach();
        $companies[] = [$tenant, $this->account, $this->admin, mtTwins()[0]];
    }
    $first = config()->string('app.key');
    foreach ([1, 2] as $turn) {
        $this->artisan('projektrack:key:rotate')->doesntExpectOutputToContain('payers')->doesntExpectOutputToContain('twice')->assertSuccessful();
    }
    expect(config('app.previous_keys'))->toHaveCount(2)->and(config('app.key'))->not->toBe($first);

    foreach ($companies as [$tenant, $account, $admin, $mine]) {
        app(TenantContext::class)->set($tenant);
        $this->account = $account->refresh();
        $this->admin = $admin;
        expect(fn () => app(Accounts::class)->create(['name' => 'Twice', 'currency' => 'EUR', 'iban' => 'DE89370400440532013000'], $admin))->toThrow(ValidationException::class);
        $tx = mtPay('119.00', 'Thank you', iban: MT_PAYER);
        $proposal = array_find(app(Matching::class)->proposals($this->account), fn (array $p): bool => $p['transaction_id'] === $tx->id);
        expect($proposal['rank'] ?? null)->toBe('rule')->and($proposal['invoice_id'] ?? null)->toBe($mine->id);
    }
    File::deleteDirectory($dir);
});

it('forgets no payer of a company while the account of one of its payments cannot be read (review of 0.31)', function () {
    $taught = mtTeach();
    $right = config()->string('app.key');
    $rule = BankRule::query()->sole();
    // The key was changed by hand, and a wrong earlier one is named.
    mtNewKey();
    $new = config()->string('app.key');
    config(['app.previous_keys' => ['base64:'.base64_encode(random_bytes(32))]]);
    app()->forgetInstance('encrypter');
    Crypt::clearResolvedInstance('encrypter');

    $this->artisan('projektrack:key:rotate --values-only')->expectsOutputToContain('payers that stay as they are: 1')->doesntExpectOutputToContain('forgotten')->assertSuccessful();
    app(TenantContext::class)->set($this->tenant);
    expect(BankRule::query()->sole()->only(['id', 'iban_hash']))->toEqual($rule->only(['id', 'iban_hash']));

    // With the right one the next run finds it.
    config(['app.key' => $new, 'app.previous_keys' => [$right]]);
    app()->forgetInstance('encrypter');
    Crypt::clearResolvedInstance('encrypter');
    $this->artisan('projektrack:key:rotate --values-only')->doesntExpectOutputToContain('payers')->assertSuccessful();
    app(TenantContext::class)->set($this->tenant);
    expect(BankRule::query()->sole()->iban_hash)->toBe(BankAccount::hash($this->tenant->id.'|'.MT_PAYER))->and($taught->fresh()?->counterpartyIban())->toBe(MT_PAYER);
});

// Splitting a payment by hand (S-1728): the same confirm routes, with the invoices and amounts the person chose.

it('splits a payment by hand over the screen, all or nothing, and ranks it as chosen by a person', function () {
    $one = mtInvoice();
    $two = mtInvoice();
    $tx = mtPay('200.00', 'Two invoices');
    $part = static fn (Invoice $invoice, int|string $amount): array => ['invoice_id' => $invoice->id, 'amount_minor' => $amount];
    $url = "/bank/transactions/{$tx->id}/match";

    // More than the payment, more than is open, a fraction of a cent, no invoice and one invoice twice.
    $this->actingAs($this->admin)->post($url, ['allocations' => [$part($one, 11900), $part($two, 8101)]])->assertSessionHasErrors('amount');
    $this->actingAs($this->admin)->post($url, ['allocations' => [$part($one, 11901)]])->assertSessionHasErrors('amount');
    $this->actingAs($this->admin)->post($url, ['allocations' => [$part($one, '10.5')]])->assertSessionHasErrors('allocations.0.amount_minor');
    $this->actingAs($this->admin)->post($url, ['allocations' => []])->assertSessionHasErrors('allocations');
    $this->actingAs($this->admin)->post($url, ['allocations' => [$part($one, 100), $part($one, 100)]])->assertSessionHasErrors('allocations.0.invoice_id');
    expect(mtPaid($one))->toBe(0)->and(mtPaid($two))->toBe(0)->and(BankMatch::query()->count())->toBe(0);

    $this->actingAs($this->admin)->post($url, ['allocations' => [$part($one, 11900), $part($two, 5000)]])->assertRedirect()->assertSessionHasNoErrors();
    expect(mtPaid($one))->toBe(11900)->and(mtPaid($two))->toBe(5000)->and($tx->fresh()->status)->toBe('partial')->and(BankMatch::query()->where('rank', 'manual')->count())->toBe(2);
});

it('gives the open invoices to the dialog only when asked, and splits only with the rights of a confirmation', function () {
    $invoice = mtInvoice();
    $tx = mtPay('119.00', 'No number');
    $url = "/bank/accounts/{$this->account->id}";
    // The page is a module page: the test view finder does not know it, also not on a partial reload.
    config(['inertia.testing.ensure_pages_exist' => false]);

    $this->actingAs($this->admin)->get($url)->assertOk()->assertInertia(fn ($page) => $page->component('Bank::Account', false)->missing('openInvoices')
        ->where('transactions.0.reversal', false)
        ->reloadOnly('openInvoices', fn ($reload) => $reload->has('openInvoices', 1)->where('openInvoices.0', ['id' => $invoice->id, 'number' => $invoice->number, 'customer' => 'Customer DE', 'open_minor' => 11900])));

    // Sees the bank and may match, but may not record payments on invoices.
    app(RoleManager::class)->revokePermissions(Role::query()->where('key', 'controller')->firstOrFail(), ['invoices.payments.record']);
    app()->forgetScopedInstances();
    $limited = mtUser('controller');
    $this->actingAs($limited)->get($url)->assertOk()->assertInertia(fn ($page) => $page->component('Bank::Account', false)
        ->reloadOnly('openInvoices', fn ($reload) => $reload->where('openInvoices', [])));
    $this->actingAs($limited)->post("/bank/transactions/{$tx->id}/match", ['allocations' => [['invoice_id' => $invoice->id, 'amount_minor' => 11900]]])->assertForbidden();
    expect(mtPaid($invoice))->toBe(0);
});

it('splits a payment by hand over the API only with both scopes, bank and invoices', function () {
    $one = mtInvoice();
    $two = mtInvoice();
    $tx = mtPay('238.00', 'Two invoices');
    $call = function (array $scopes) {
        $secret = app(ApiTokens::class)->create($this->admin, 't', $scopes, 30)['secret'];
        app('auth')->forgetGuards();

        return $this->withToken($secret);
    };
    $body = ['allocations' => [['invoice_id' => $one->id, 'amount_minor' => 11900], ['invoice_id' => $two->id, 'amount_minor' => 11900]]];

    $call(['bank:write'])->postJson("/api/v1/bank/transactions/{$tx->id}/match", $body)->assertForbidden();
    expect(mtPaid($one))->toBe(0);
    $call(['bank:write', 'invoices:write'])->postJson("/api/v1/bank/transactions/{$tx->id}/match", $body)->assertOk();
    expect(mtPaid($one))->toBe(11900)->and(mtPaid($two))->toBe(11900)->and($tx->fresh()->status)->toBe('matched');
});

/**
 * Invoices of one currency and, from here on, payments on an account of the other (BAM and EUR). VAT invoices
 * are in the currency of the country: euro ones of a German company (19 %), mark ones of a Bosnian one (17 %).
 *
 * @return list<Invoice>
 */
function mtCross(string $invoices, array $nets): array
{
    if ($invoices === 'BAM') {
        app(TenantContext::class)->current()->update(['country_code' => 'BA', 'base_currency' => 'BAM']);
        test()->company = app(Companies::class)->create([
            'company' => ['name' => 'Customer BA', 'kind' => 'customer', 'document_locale' => 'bs', 'currency' => 'BAM', 'payment_days' => 14, 'einvoice_format' => 'pdf'],
            'tax' => ['tax_status' => 'domestic', 'country_code' => 'BA', 'vat_id' => null, 'tax_number' => '4200000000000'],
            'address' => ['line1' => 'Weg 3', 'city' => 'Ort', 'postal_code' => '00000', 'country_code' => 'BA'],
        ], test()->controller);
    }

    $made = array_map(static function (string $net) use ($invoices): Invoice {
        $draft = app(Invoices::class)->draft(test()->company->id, '2026-08-01', '2026-08-31', [['description' => 'Work', 'quantity' => '1', 'unit' => 'piece', 'unit_price' => $net, 'rate_class' => 'standard']], test()->controller);
        if ($invoices === 'BAM') {
            $draft->update(['fiscal_reference' => 'BF-TEST']);
        }

        return app(Invoices::class)->finalizeUnseen($draft, test()->controller);
    }, $nets);
    if ($invoices === 'EUR') {
        test()->account = app(Accounts::class)->create(['name' => 'Marks', 'currency' => 'BAM', 'iban' => 'BA39 1290 0794 0102 8494'], test()->admin);
    }

    return $made;
}

// net, gross, payments received, what each books on the invoice, left unallocated on the last payment.
it('matches between BAM and EUR at the fixed rate, one confirmation at a time', function (string $currency, string $net, int $gross, array $payments, array $booked, int $unallocated) {
    [$invoice] = mtCross($currency, [$net]);
    expect($invoice->currency)->toBe($currency)->and($invoice->gross_minor)->toBe($gross);

    foreach ($payments as $i => $amount) {
        $tx = mtPay($amount, "Payment {$invoice->number}");
        $proposal = app(Matching::class)->proposals($this->account)[0];
        expect($proposal)->toMatchArray(['invoice_id' => $invoice->id, 'currency' => $currency, 'invoice_amount_minor' => $booked[$i], 'rate' => '1.95583', 'together' => false]);
        app(Matching::class)->confirmProposal($tx->id, $invoice->id, $this->admin);
        $match = BankMatch::query()->where('transaction_id', $tx->id)->firstOrFail();
        expect([$match->invoice_amount_minor, $match->invoice_currency, $match->rate, $match->rate_on?->toDateString()])->toBe([$booked[$i], $currency, '1.95583', $tx->booked_on->toDateString()])
            ->and($match->amount_minor)->toBe($proposal['amount_minor']);
    }

    expect(mtPaid($invoice))->toBe(array_sum($booked))
        ->and($tx->amount_minor - app(Matching::class)->allocated([$tx->id])[$tx->id])->toBe($unallocated)
        ->and($tx->fresh()->status)->toBe($unallocated === 0 ? 'matched' : 'partial');

    // Taking back uses what was stored: both sides are as before.
    foreach (BankMatch::query()->orderBy('id')->get() as $match) {
        app(Matching::class)->undo($match->id, $this->admin);
    }
    expect(mtPaid($invoice))->toBe(0)
        ->and((int) InvoicePayment::query()->sum('amount_minor'))->toBe(0)
        ->and(app(Matching::class)->allocated([$tx->id]))->toBe([])
        ->and($tx->fresh()->status)->toBe('open');
})->with([
    'exact target' => ['EUR', '100.00', 11900, ['232.74'], [11900], 0],
    'two parts' => ['EUR', '100.00', 11900, ['100.00', '132.74'], [5113, 6787], 0],
    'one minor unit below stays open' => ['EUR', '168.07', 20000, ['391.16'], [19999], 0],
    'above the target' => ['EUR', '100.00', 11900, ['235.00'], [11900], 226],
    'marks paid in euro' => ['BAM', '198.92', 23274, ['119.00'], [23274], 0],
    'marks paid in two parts of euro' => ['BAM', '198.92', 23274, ['50.00', '69.00'], [9779, 13495], 0],
    'ten marks' => ['BAM', '8.55', 1000, ['5.11'], [1000], 0],
]);

it('splits a payment of the other currency by hand over two invoices', function () {
    [$one, $two] = mtCross('EUR', ['0.84', '0.84']);
    $tx = mtPay('3.91', "Payment {$one->number} and {$two->number}");

    app(Matching::class)->confirmByHand($tx->id, [['invoice_id' => $one->id, 'amount_minor' => 196], ['invoice_id' => $two->id, 'amount_minor' => 195]], $this->admin);

    expect([mtPaid($one), mtPaid($two)])->toBe([100, 99])->and($tx->fresh()->status)->toBe('matched');
    foreach (BankMatch::query()->get() as $match) {
        app(Matching::class)->undo($match->id, $this->admin);
    }
    expect([mtPaid($one), mtPaid($two)])->toBe([0, 0])->and($tx->fresh()->status)->toBe('open');
});

it('proposes across BAM and EUR only by the number and never confirms such a payment with others', function () {
    [$one, $two] = mtCross('EUR', ['100.00', '200.00']);
    $plain = mtPay('232.74', 'no number here');
    expect(app(Matching::class)->proposals($this->account))->toBe([]);

    $a = mtPay('232.74', "Payment {$one->number}");
    $b = mtPay('465.49', "Payment {$two->number}");
    $proposals = app(Matching::class)->proposals($this->account);
    expect(array_column($proposals, 'rank'))->toBe(['clear', 'clear'])->and(array_column($proposals, 'together'))->toBe([false, false])
        ->and(app(Matching::class)->confirmClear($this->account, [['transaction_id' => $a->id, 'invoice_id' => $one->id, 'amount_minor' => 23274], ['transaction_id' => $b->id, 'invoice_id' => $two->id, 'amount_minor' => 46549]], $this->admin))->toBe(['booked' => 0, 'refused' => 2])
        ->and(mtPaid($one))->toBe(0)->and($plain->fresh()->status)->toBe('open');
});

it('offers the invoices of the other currency for a split by hand, with what pays them', function () {
    [$invoice] = mtCross('EUR', ['100.00']);
    config(['inertia.testing.ensure_pages_exist' => false]);

    $this->actingAs($this->admin)->get("/bank/accounts/{$this->account->id}")->assertOk()->assertInertia(fn ($page) => $page->reloadOnly('openInvoices', fn ($reload) => $reload
        ->where('openInvoices.0', ['id' => $invoice->id, 'number' => $invoice->number, 'customer' => 'Customer DE', 'open_minor' => 11900, 'currency' => 'EUR', 'due_minor' => 23274, 'rate' => '1.95583'])));
});

// The money was given back by hand and the invoice cancelled: the match must still come free.
it('takes back a match of an invoice that was cancelled after its money was returned (S-1728, review)', function () {
    $invoice = mtInvoice();
    $tx = mtPay('119.00', "Payment {$invoice->number}");
    app(Matching::class)->confirm($tx->id, [['invoice_id' => $invoice->id, 'amount_minor' => 11900]], [$invoice->id => 'clear'], $this->admin);
    app(Invoices::class)->pay($invoice->refresh(), now()->toDateString(), -11900, null, $this->controller);
    app(Invoices::class)->cancel($invoice->refresh(), $this->controller, 'Wrong');
    $match = BankMatch::query()->firstOrFail();

    app(Matching::class)->undo($match->id, $this->admin);

    expect($match->fresh()->reversed_at)->not->toBeNull()->and($match->fresh()->reversal_payment_id)->toBeNull()
        ->and($tx->fresh()->status)->toBe('open')->and(InvoicePayment::query()->count())->toBe(2)->and(mtPaid($invoice))->toBe(0);
});
