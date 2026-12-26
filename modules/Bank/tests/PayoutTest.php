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
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Modules\Bank\Domain\Accounts;
use Modules\Bank\Domain\BankPayout;
use Modules\Bank\Domain\BankTransaction;
use Modules\Bank\Domain\Matching;
use Modules\Bank\Domain\Payouts;
use Modules\Bank\Domain\Statements;
use Modules\Crm\Domain\Companies;
use Modules\Expenses\Domain\Expense;
use Modules\Expenses\Domain\ExpensePayment;
use Modules\Expenses\Domain\Expenses;
use Modules\Expenses\Domain\PayeeAccounts;
use Modules\Expenses\Domain\UndoneExpensePayment;
use Modules\Projects\Domain\Project;

/*
 * S-1728: an outgoing payment of the bank is matched to the expenses it pays back, by a person's confirmation.
 * Money logic: the sums agree to the minor unit, same currency, one payment books once, the mark can be taken
 * back. Synthetic names and public example IBANs only.
 */

const PO_ANNA = 'GB82WEST12345698765432';
const PO_BEN = 'FR1420041010050500013M02606';
const PO_OTHER = 'BA391290079401028494';

beforeEach(function () {
    $this->travelTo('2026-11-02 09:00:00');
    Storage::fake('local');
    $this->tenant->update(['country_code' => 'DE', 'base_currency' => 'EUR', 'timezone' => 'Europe/Berlin']);
    foreach (['bank', 'expenses'] as $module) {
        app(TenantModules::class)->enable($module);
    }
    $this->controller = poUser('controller');
    $this->anna = poUser('employee', 'Anna Synthetic');
    $this->ben = poUser('employee', 'Ben Šimić-Test');
    $this->withSession(['auth.password_confirmed_at' => time()]);
    $company = app(Companies::class)->create([
        'company' => ['name' => 'Customer DE', 'kind' => 'customer', 'document_locale' => 'en', 'currency' => 'EUR', 'payment_days' => 14, 'einvoice_format' => 'pdf'],
        'tax' => ['tax_status' => 'domestic', 'country_code' => 'DE', 'vat_id' => null],
        'address' => ['line1' => 'Weg 2', 'city' => 'Ort', 'postal_code' => '1000', 'country_code' => 'DE'],
    ], $this->controller);
    $this->project = Project::query()->create(['number' => 'P-00001', 'name' => 'Project', 'company_id' => $company->id, 'status' => 'active', 'billing_model' => 'time_and_material', 'currency' => 'EUR']);
    $this->account = app(Accounts::class)->create(['name' => 'Main', 'currency' => 'EUR', 'iban' => 'DE89 3704 0044 0532 0130 00'], $this->controller);
});

function poUser(string $role, ?string $name = null): User
{
    $user = User::factory()->withTwoFactor()->create(['locale' => 'en', ...($name === null ? [] : ['name' => $name])]);
    app(RoleManager::class)->assign($user, Role::query()->where('key', $role)->firstOrFail());
    app()->forgetScopedInstances();

    return $user;
}

/** Approved now: the clock of the test says on which day. */
function poApproved(User $user, int $minor, string $currency = 'EUR'): Expense
{
    $expense = new Expense;
    $expense->forceFill(['user_id' => $user->id, 'project_id' => test()->project->id, 'type' => 'hotel', 'spent_on' => '2026-11-01', 'description' => 'Two nights', 'amount_minor' => $minor, 'tax_minor' => 0, 'currency' => $currency, 'rebillable' => false, 'status' => 'approved', 'decided_by' => test()->controller->id, 'decided_at' => now(), 'approved_at' => now()])->save();

    return $expense;
}

/** One booking on the account, imported like a real file; the clock goes to its day. */
function poPay(string $amount, string $name = 'Synthetic Payee', ?string $iban = null, string $mark = 'DBIT', bool $reversal = false, ?string $day = null, string $text = 'Expenses paid back'): BankTransaction
{
    // The database starts empty in every test, so the days start over too.
    $n = BankTransaction::query()->count() + 1;
    $day ??= sprintf('2026-11-%02d', min(28, 2 + $n));
    if ($day.' 12:00:00' > now()->toDateTimeString()) {
        test()->travelTo($day.' 12:00:00');
    }
    $party = $mark === 'DBIT' ? 'Cdtr' : 'Dbtr';
    $xml = '<?xml version="1.0" encoding="UTF-8"?><Document xmlns="urn:iso:std:iso:20022:tech:xsd:camt.053.001.02"><BkToCstmrStmt><Stmt><Id>PO-'.$n.'</Id><Acct><Id><IBAN>DE89370400440532013000</IBAN></Id><Ccy>EUR</Ccy></Acct>'
        .'<Ntry><Amt Ccy="EUR">'.$amount.'</Amt><CdtDbtInd>'.$mark.'</CdtDbtInd><RvslInd>'.($reversal ? 'true' : 'false').'</RvslInd><Sts>BOOK</Sts><BookgDt><Dt>'.$day.'</Dt></BookgDt><AcctSvcrRef>PO-REF-'.$n.'</AcctSvcrRef>'
        ."<NtryDtls><TxDtls><RltdPties><{$party}><Nm>{$name}</Nm></{$party}>".($iban === null ? '' : "<{$party}Acct><Id><IBAN>{$iban}</IBAN></Id></{$party}Acct>").'</RltdPties><RmtInf><Ustrd>'.$text.'</Ustrd></RmtInf></TxDtls></NtryDtls></Ntry></Stmt></BkToCstmrStmt></Document>';
    app(Statements::class)->import(test()->account, UploadedFile::fake()->createWithContent("p{$n}.xml", $xml), test()->controller);

    return BankTransaction::query()->where('account_id', test()->account->id)->where('bank_ref', "PO-REF-{$n}")->firstOrFail();
}

/** @return list<array<string, mixed>> */
function poProposals(?User $by = null): array
{
    return app(Payouts::class)->proposals(test()->account, $by ?? test()->controller);
}

/** @param list<Expense> $expenses */
function poConfirm(BankTransaction $transaction, array $expenses, ?User $by = null): void
{
    app(Payouts::class)->confirm($transaction->id, array_map(static fn (Expense $e): string => $e->id, $expenses), $by ?? test()->controller);
}

/** @return array<string, int> the paid mark per expense id */
function poPaid(): array
{
    return ExpensePayment::query()->pluck('expense_id')->countBy()->all();
}

it('proposes an outgoing payment to the account of a person and marks the expense only after a confirmation', function () {
    app(PayeeAccounts::class)->set($this->anna, 'Anna Synthetic', PO_ANNA, $this->anna);
    $expense = poApproved($this->anna, 4000);
    $tx = poPay('40.00', 'Somebody Else', PO_ANNA);

    expect(poProposals())->toBe([['transaction_id' => $tx->id, 'user_id' => $this->anna->id, 'name' => 'Anna Synthetic', 'rank' => 'clear', 'amount_minor' => 4000, 'count' => 1, 'expense_ids' => [$expense->id]]])
        ->and(ExpensePayment::query()->count())->toBe(0)->and($tx->fresh()->status)->toBe('open');

    poConfirm($tx, [$expense]);

    $mark = ExpensePayment::query()->sole();
    expect($mark->expense_id)->toBe($expense->id)->and($mark->paid_back_on->toDateString())->toBe($tx->booked_on->toDateString())->and($mark->reference)->toBe('Bank '.$tx->bank_ref)
        ->and($tx->fresh()->status)->toBe('matched')
        ->and(BankPayout::query()->sole()->only(['expense_id', 'payment_id', 'amount_minor', 'rank']))->toBe(['expense_id' => $expense->id, 'payment_id' => $mark->id, 'amount_minor' => 4000, 'rank' => 'clear'])
        ->and(poProposals())->toBe([]);
    $context = (string) AuditEntry::query()->where('action', 'bank.payout_confirmed')->sole()->context;
    expect($context)->toContain($expense->id)->toContain('"count":1')->toContain($this->anna->id)->not->toContain('GB82')->not->toContain('amount')->not->toContain('Anna');
});

it('takes the sum of several expenses to the minor unit and nothing that is a cent off', function () {
    app(PayeeAccounts::class)->set($this->anna, 'Anna Synthetic', PO_ANNA, $this->anna);
    $expenses = [poApproved($this->anna, 10050), poApproved($this->anna, 2525)];
    $near = poPay('125.74', 'Anna Synthetic', PO_ANNA);
    expect(poProposals())->toBe([])->and(fn () => poConfirm($near, $expenses))->toThrow(ValidationException::class);

    $tx = poPay('125.75', 'Anna Synthetic', PO_ANNA);
    expect(poProposals()[0]['transaction_id'])->toBe($tx->id)->and(poProposals()[0]['count'])->toBe(2)->and(poProposals()[0]['amount_minor'])->toBe(12575);
    poConfirm($tx, $expenses);
    expect(poPaid())->toHaveCount(2)->and((int) BankPayout::query()->sum('amount_minor'))->toBe(12575)->and($near->fresh()->status)->toBe('open');
});

it('proposes one of several expenses when only that one has the amount, and refuses another choice than proposed', function () {
    app(PayeeAccounts::class)->set($this->anna, 'Anna Synthetic', PO_ANNA, $this->anna);
    $hotel = poApproved($this->anna, 4000);
    $meal = poApproved($this->anna, 2500);
    $tx = poPay('25.00', 'Anna Synthetic', PO_ANNA);

    expect(poProposals()[0]['expense_ids'])->toBe([$meal->id])
        ->and(fn () => poConfirm($tx, [$hotel]))->toThrow(ValidationException::class)
        ->and(fn () => poConfirm($tx, [$hotel, $meal]))->toThrow(ValidationException::class)
        ->and(ExpensePayment::query()->count())->toBe(0);
    poConfirm($tx, [$meal]);
    expect(array_keys(poPaid()))->toBe([$meal->id]);
});

it('leaves out what was approved after the payment or after the transfer file was made', function () {
    $first = [poApproved($this->anna, 1000), poApproved($this->anna, 2000)];
    $this->travelTo('2026-11-10 09:00:00');
    poApproved($this->anna, 500);
    $early = poPay('35.00', 'Anna Synthetic', day: '2026-11-09');
    $tx = poPay('30.00', 'Anna Synthetic', day: '2026-11-12');

    $proposals = poProposals();
    expect(array_column($proposals, 'transaction_id'))->toBe([$tx->id])->and($proposals[0]['expense_ids'])->toBe(array_column($first, 'id'))
        ->and(fn () => poConfirm($early, $first))->toThrow(ValidationException::class);
});

it('ranks by name without an account and by amount alone only when exactly one person fits', function () {
    $expense = poApproved($this->ben, 3300);
    $byName = poPay('33.00', 'BEN SIMIC TEST');
    $byAmount = poPay('33.00', 'Unknown Company');
    expect(array_column(poProposals(), 'rank', 'transaction_id'))->toEqual([$byName->id => 'name', $byAmount->id => 'amount']);

    // A second person with the same total, approved before both payments: the amount alone says nothing any more, the name still does.
    $this->travelTo('2026-11-02 09:00:00');
    poApproved($this->anna, 3300);
    $this->travelTo('2026-11-20 09:00:00');
    expect(array_column(poProposals(), 'rank', 'transaction_id'))->toEqual([$byName->id => 'name']);
    poConfirm($byName, [$expense]);
    expect(array_column(poProposals(), 'rank', 'transaction_id'))->toEqual([$byAmount->id => 'amount']);
});

it('does not guess by amount when the money went to another account than the one of the person', function () {
    app(PayeeAccounts::class)->set($this->anna, 'Anna Synthetic', PO_ANNA, $this->anna);
    app(PayeeAccounts::class)->set($this->ben, 'Ben Synthetic', PO_BEN, $this->ben);
    poApproved($this->anna, 4000);
    poPay('40.00', 'Landlord', PO_OTHER);
    // The account of another person decides who it was, also when only the amount of somebody else would fit.
    poPay('40.00', 'Ben Synthetic', PO_BEN);

    expect(poProposals())->toBe([]);
});

it('proposes no credit, no reversal, no other currency and no payment the bank took back', function () {
    $euro = poApproved($this->anna, 4000);
    poApproved($this->ben, 5000, 'USD');
    poPay('40.00', 'Anna Synthetic', mark: 'CRDT');
    poPay('50.00', 'Ben Šimić-Test');
    expect(poProposals())->toBe([]);

    $tx = poPay('40.00', 'Anna Synthetic');
    expect(poProposals())->toHaveCount(1);
    poPay('40.00', 'Anna Synthetic', mark: 'CRDT', reversal: true);
    expect(poProposals())->toBe([])->and(fn () => poConfirm($tx, [$euro]))->toThrow(ValidationException::class)->and(ExpensePayment::query()->count())->toBe(0);
});

it('books a payment once and an expense once, also when two payments fit it', function () {
    $expense = poApproved($this->anna, 4000);
    $first = poPay('40.00', 'Anna Synthetic');
    $second = poPay('40.00', 'Anna Synthetic');
    expect(poProposals())->toHaveCount(2);

    poConfirm($first, [$expense]);
    expect(fn () => poConfirm($first, [$expense]))->toThrow(ValidationException::class)
        ->and(fn () => poConfirm($second, [$expense]))->toThrow(ValidationException::class)
        ->and(ExpensePayment::query()->count())->toBe(1)->and(BankPayout::query()->count())->toBe(1)
        ->and($second->fresh()->status)->toBe('open')->and(poProposals())->toBe([]);

    // A matched payment takes no second expense of the same amount.
    $other = poApproved($this->anna, 4000);
    expect(fn () => poConfirm($first, [$other]))->toThrow(ValidationException::class)->and(ExpensePayment::query()->count())->toBe(1);
});

it('writes nothing when an expense was given back or paid meanwhile', function () {
    $expenses = [poApproved($this->anna, 1000), poApproved($this->anna, 2000)];
    $tx = poPay('30.00', 'Anna Synthetic');
    app(Expenses::class)->payBack($this->controller, [$expenses[1]->id], '2026-11-02');

    expect(fn () => poConfirm($tx, $expenses))->toThrow(ValidationException::class)
        ->and(ExpensePayment::query()->count())->toBe(1)->and(BankPayout::query()->count())->toBe(0)->and($tx->fresh()->status)->toBe('open');
});

it('takes a confirmed payout back and leaves both in the history', function () {
    $expenses = [poApproved($this->anna, 1000), poApproved($this->anna, 2000)];
    $tx = poPay('30.00', 'Anna Synthetic');
    poConfirm($tx, $expenses);

    app(Payouts::class)->undo($tx->id, $this->controller);
    expect(ExpensePayment::query()->count())->toBe(0)->and($tx->fresh()->status)->toBe('open')
        // They stay in the records as undone (S-1832).
        ->and(UndoneExpensePayment::query()->count())->toBe(2)
        ->and(BankPayout::query()->whereNotNull('reversed_at')->count())->toBe(2)
        ->and(AuditEntry::query()->where('action', 'bank.payout_undone')->sole()->context)->toContain('"count":2')
        ->and(AuditEntry::query()->where('action', 'expenses.paid_back_undone')->count())->toBe(2)
        ->and(fn () => app(Payouts::class)->undo($tx->id, $this->controller))->toThrow(ValidationException::class);

    poConfirm($tx, $expenses);
    expect(ExpensePayment::query()->count())->toBe(2)->and(BankPayout::query()->count())->toBe(4);
});

it('leaves a mark alone that was set by hand after the one of the bank was removed there', function () {
    $expense = poApproved($this->anna, 1000);
    $tx = poPay('10.00', 'Anna Synthetic');
    poConfirm($tx, [$expense]);
    app(Expenses::class)->undoPayBack($this->controller, [$expense->id], 'Wrong');
    app(Expenses::class)->payBack($this->controller, [$expense->id], '2026-11-02', 'cash');

    app(Payouts::class)->undo($tx->id, $this->controller);
    expect(ExpensePayment::query()->sole()->reference)->toBe('cash')->and($tx->fresh()->status)->toBe('open');
});

it('needs the right to match and the right to mark expenses paid, and never pays the own expenses', function () {
    $expense = poApproved($this->anna, 1000);
    $tx = poPay('10.00', 'Anna Synthetic');
    // A controller who may match payments, but no longer mark expenses paid.
    $role = Role::query()->where('key', 'controller')->firstOrFail();
    app(RoleManager::class)->revokePermissions($role, ['expenses.approve']);
    app()->forgetScopedInstances();
    $matcher = poUser('controller');

    expect(fn () => poConfirm($tx, [$expense], $matcher))->toThrow(AuthorizationException::class)
        ->and(fn () => poProposals($matcher))->toThrow(AuthorizationException::class)
        ->and(fn () => app(Payouts::class)->undo($tx->id, $matcher))->toThrow(AuthorizationException::class);
    $this->actingAs($matcher)->post("/bank/transactions/{$tx->id}/payout", ['expense_ids' => [$expense->id]])->assertForbidden();
    $this->actingAs($matcher)->get("/bank/accounts/{$this->account->id}")->assertOk()->assertInertia(fn ($page) => $page->has('payouts', 0)->where('can.payout', false));

    app(RoleManager::class)->grant($role, ['expenses.approve']);
    app()->forgetScopedInstances();
    $own = poApproved($this->controller, 7700);
    $mine = poPay('77.00', $this->controller->name);
    expect(fn () => poConfirm($mine, [$own]))->toThrow(ValidationException::class)->and(ExpensePayment::query()->count())->toBe(0);
});

it('shows, confirms and takes back on the page, without an account number', function () {
    app(PayeeAccounts::class)->set($this->anna, 'Anna Synthetic', PO_ANNA, $this->anna);
    $expense = poApproved($this->anna, 4000);
    $tx = poPay('40.00', 'Anna Synthetic', PO_ANNA);

    $this->actingAs($this->controller)->get("/bank/accounts/{$this->account->id}")->assertOk()->assertDontSee('GB82WEST')
        ->assertInertia(fn ($page) => $page->has('payouts', 1)->where('payouts.0.expense_ids.0', $expense->id)->where('can.payout', true));
    $this->actingAs($this->controller)->post("/bank/transactions/{$tx->id}/payout", ['expense_ids' => [$expense->id]])->assertSessionHasNoErrors()->assertRedirect("/bank/accounts/{$this->account->id}");
    $this->actingAs($this->controller)->get("/bank/accounts/{$this->account->id}")->assertInertia(fn ($page) => $page->has('payouts', 0)->where('transactions.0.payout.amount_minor', 4000)->where('transactions.0.payout.count', 1));
    $this->actingAs($this->controller)->post("/bank/transactions/{$tx->id}/payout/undo")->assertSessionHasNoErrors();
    expect(ExpensePayment::query()->count())->toBe(0);

    app(TenantModules::class)->disable('expenses');
    app()->forgetScopedInstances();
    $this->actingAs($this->controller)->post("/bank/transactions/{$tx->id}/payout", ['expense_ids' => [$expense->id]])->assertForbidden();
});

it('proposes, confirms and takes back over the API with the scopes of bank and expenses', function () {
    $expense = poApproved($this->anna, 4000);
    $tx = poPay('40.00', 'Anna Synthetic');
    // An own token needs the right to make tokens, which the administrator has.
    $admin = poUser('admin');
    $api = function (array $scopes) use ($admin) {
        $secret = app(ApiTokens::class)->create($admin, 't', $scopes, 30)['secret'];
        app('auth')->forgetGuards();

        return $this->withToken($secret);
    };

    $api(['bank:read'])->getJson("/api/v1/bank/accounts/{$this->account->id}/payout-proposals")->assertForbidden();
    $api(['bank:read', 'expenses:read'])->getJson("/api/v1/bank/accounts/{$this->account->id}/payout-proposals")->assertOk()->assertJsonPath('data.0.expense_ids.0', $expense->id)->assertJsonPath('data.0.amount_minor', 4000);
    $api(['bank:write'])->postJson("/api/v1/bank/transactions/{$tx->id}/payout", ['expense_ids' => [$expense->id]])->assertForbidden();
    $api(['bank:write', 'expenses:write'])->postJson("/api/v1/bank/transactions/{$tx->id}/payout", ['expense_ids' => [$expense->id]])->assertOk()->assertJson(['done' => true]);
    expect(ExpensePayment::query()->count())->toBe(1);
    $api(['bank:write', 'expenses:write'])->postJson("/api/v1/bank/transactions/{$tx->id}/payout/undo")->assertOk()->assertJson(['done' => true]);
    expect(ExpensePayment::query()->count())->toBe(0);
});

it('gives a returned payment back to the debit it was made of, not to a later one of the same amount', function () {
    app(PayeeAccounts::class)->set($this->anna, 'Anna Synthetic', PO_ANNA, $this->anna);
    poApproved($this->anna, 5000);
    poApproved($this->ben, 5000);
    $anna = poPay('50.00', 'Anna Synthetic', PO_ANNA);
    $ben = poPay('50.00', 'Ben Šimić-Test', PO_BEN);
    poPay('50.00', 'Anna Synthetic', PO_ANNA, mark: 'CRDT', reversal: true);

    expect(array_keys(app(Matching::class)->returned($this->account)))->toBe([$anna->id])
        ->and(array_column(poProposals(), 'transaction_id'))->toBe([$ben->id]);
});

it('knows a returned payment by the account of the other side, whatever name the bank writes', function () {
    poApproved($this->anna, 5000);
    $first = poPay('50.00', 'A. Synthetic', PO_ANNA);
    poPay('50.00', 'Somebody Else', PO_BEN);
    poPay('50.00', 'Returned funds', PO_ANNA, mark: 'CRDT', reversal: true);

    expect(array_keys(app(Matching::class)->returned($this->account)))->toBe([$first->id]);
});
