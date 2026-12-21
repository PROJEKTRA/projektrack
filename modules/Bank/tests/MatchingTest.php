<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Authorization\RoleManager;
use App\Models\AuditEntry;
use App\Models\Role;
use App\Models\User;
use App\Modules\TenantModules;
use App\Settings\Settings;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Modules\Bank\Domain\Accounts;
use Modules\Bank\Domain\BankMatch;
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

beforeEach(function () {
    $this->travelTo('2026-09-30 09:00:00');
    Storage::fake('local');
    $this->tenant->update(['country_code' => 'DE', 'base_currency' => 'EUR', 'timezone' => 'Europe/Berlin']);
    foreach (['bank', 'invoices'] as $module) {
        app(TenantModules::class)->enable($module);
    }
    $this->admin = mtUser('admin');
    $this->controller = mtUser('controller');
    app(Settings::class)->save('invoices', ['legal_name' => 'Synthetic Seller GmbH', 'street' => 'Teststr. 1', 'postal_code' => '70173', 'city' => 'Stuttgart', 'tax_number' => '99/999/99999', 'vat_id' => 'DE999999999', 'vat_status' => 'registered', 'bank' => 'Test Bank', 'iban' => 'DE89 3704 0044 0532 0130 00', 'bic' => 'TESTDEXX', 'contact' => 'billing@example.test', 'contact_name' => 'Test Contact', 'contact_phone' => '+49 000 0000', 'contact_email' => 'billing@example.test', 'legal_texts_confirmed' => true], $this->admin);
    app()->forgetScopedInstances();
    $this->company = app(Companies::class)->create([
        'company' => ['name' => 'Customer DE', 'kind' => 'customer', 'document_locale' => 'en', 'currency' => 'EUR', 'payment_days' => 14, 'einvoice_format' => 'pdf'],
        'tax' => ['tax_status' => 'domestic', 'country_code' => 'DE', 'vat_id' => null],
        'address' => ['line1' => 'Weg 2', 'city' => 'Ort', 'postal_code' => '1000', 'country_code' => 'DE'],
        'contacts' => [['last_name' => 'Accounts', 'email' => 'billing@customer.test', 'invoice_recipient' => true]],
    ], $this->controller);
    $this->account = app(Accounts::class)->create(['name' => 'Main', 'currency' => 'EUR', 'iban' => 'DE89 3704 0044 0532 0130 00'], $this->admin);
});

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
function mtPay(string $amount, string $text, string $mark = 'CRDT', ?string $ref = null, bool $reversal = false, ?string $day = null, bool $travel = true): BankTransaction
{
    static $n = 0;
    $n++;
    $day ??= sprintf('2026-10-%02d', min(28, $n));
    if ($travel && $day.' 12:00:00' > now()->toDateTimeString()) {
        test()->travelTo($day.' 12:00:00');
    }
    $xml = '<?xml version="1.0" encoding="UTF-8"?><Document xmlns="urn:iso:std:iso:20022:tech:xsd:camt.053.001.02"><BkToCstmrStmt><Stmt><Id>MT-'.$n.'</Id><Acct><Id><IBAN>DE89370400440532013000</IBAN></Id><Ccy>EUR</Ccy></Acct>'
        .'<Ntry><Amt Ccy="EUR">'.$amount.'</Amt><CdtDbtInd>'.$mark.'</CdtDbtInd><RvslInd>'.($reversal ? 'true' : 'false').'</RvslInd><Sts>BOOK</Sts><BookgDt><Dt>'.$day.'</Dt></BookgDt><ValDt><Dt>'.$day.'</Dt></ValDt>'
        .($ref !== null ? '<AcctSvcrRef>'.$ref.'</AcctSvcrRef>' : '')
        .'<NtryDtls><TxDtls><RltdPties><Dbtr><Nm>Synthetic Customer GmbH</Nm></Dbtr></RltdPties><RmtInf><Ustrd>'.$text.'</Ustrd></RmtInf></TxDtls></NtryDtls></Ntry></Stmt></BkToCstmrStmt></Document>';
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
