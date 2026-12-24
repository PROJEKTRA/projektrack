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
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\Bank\Contracts\SupplierInvoices;
use Modules\Bank\Domain\Accounts;
use Modules\Bank\Domain\BankSupplierPayout;
use Modules\Bank\Domain\BankTransaction;
use Modules\Bank\Domain\NoSupplierInvoices;
use Modules\Bank\Domain\Statements;
use Modules\Bank\Domain\SupplierPayouts;

/*
 * S-1749: an outgoing payment is matched to the supplier invoice it names, by a person's confirmation. The
 * bank asks a contract; here a list in memory answers it, so nothing outside the bank is needed.
 */

beforeEach(function () {
    $this->travelTo('2026-11-10 09:00:00');
    Storage::fake('local');
    $this->tenant->update(['country_code' => 'BA', 'base_currency' => 'BAM', 'timezone' => 'Europe/Sarajevo']);
    foreach (['bank', 'invoices'] as $module) {
        app(TenantModules::class)->enable($module);
    }
    app()->forgetScopedInstances();
    $this->controller = User::factory()->withTwoFactor()->create(['locale' => 'en']);
    app(RoleManager::class)->assign($this->controller, Role::query()->where('key', 'controller')->firstOrFail());
    app()->forgetScopedInstances();
    $this->withSession(['auth.password_confirmed_at' => time()])->actingAs($this->controller);
    $this->account = app(Accounts::class)->create(['name' => 'Main', 'currency' => 'BAM', 'iban' => 'BA39 1290 0794 0102 8494'], $this->controller);
    $this->bills = new class implements SupplierInvoices
    {
        public bool $allowed = true;

        /** @var array<string, array{number: string, currency: string, due: int, paid: string|null}> */
        public array $all = [];

        /** @var array<string, string> the invoice of each payment */
        public array $payments = [];

        public function add(string $number, int $due, string $currency = 'BAM'): string
        {
            $this->all[$id = strtolower((string) Str::ulid())] = ['number' => $number, 'currency' => $currency, 'due' => $due, 'paid' => null];

            return $id;
        }

        public function allowed(User $by): bool
        {
            return $this->allowed;
        }

        public function unpaid(User $by, string $currency): array
        {
            $open = array_filter($this->all, fn (array $i): bool => $i['paid'] === null && $i['currency'] === $currency);

            return array_values(array_map(fn (string $id, array $i): array => ['id' => $id, 'number' => $i['number'], 'supplier' => 'Papir d.o.o.'], array_keys($open), $open));
        }

        public function due(User $by, array $ids): array
        {
            return array_map(fn (array $i): int => $i['due'], array_intersect_key($this->all, array_flip($ids)));
        }

        public function pay(string $id, string $currency, int $minor, string $on, User $by): string
        {
            $this->all[$id]['paid'] = $on;
            $this->payments[$payment = strtolower((string) Str::ulid())] = $id;

            return $payment;
        }

        public function takeBack(string $paymentId, User $by): void
        {
            $this->all[$this->payments[$paymentId]]['paid'] = null;
        }
    };
    app()->instance(SupplierInvoices::class, $this->bills);
});

/** One booking on the account, imported like a real file. */
function spPay(string $amount, string $text, string $mark = 'DBIT', bool $reversal = false, string $day = '2026-11-09'): BankTransaction
{
    $n = BankTransaction::query()->count() + 1;
    $party = $mark === 'DBIT' ? 'Cdtr' : 'Dbtr';
    $xml = '<?xml version="1.0" encoding="UTF-8"?><Document xmlns="urn:iso:std:iso:20022:tech:xsd:camt.053.001.02"><BkToCstmrStmt><Stmt><Id>SP-'.$n.'</Id><Acct><Id><IBAN>BA391290079401028494</IBAN></Id><Ccy>BAM</Ccy></Acct>'
        .'<Ntry><Amt Ccy="BAM">'.$amount.'</Amt><CdtDbtInd>'.$mark.'</CdtDbtInd><RvslInd>'.($reversal ? 'true' : 'false').'</RvslInd><Sts>BOOK</Sts><BookgDt><Dt>'.$day.'</Dt></BookgDt><AcctSvcrRef>SP-REF-'.$n.'</AcctSvcrRef>'
        ."<NtryDtls><TxDtls><RltdPties><{$party}><Nm>Synthetic Supplier</Nm></{$party}></RltdPties><RmtInf><Ustrd>{$text}</Ustrd></RmtInf></TxDtls></NtryDtls></Ntry></Stmt></BkToCstmrStmt></Document>";
    app(Statements::class)->import(test()->account, UploadedFile::fake()->createWithContent("p{$n}.xml", $xml), test()->controller);

    return BankTransaction::query()->where('bank_ref', "SP-REF-{$n}")->firstOrFail();
}

/** @return list<array<string, mixed>> */
function spProposals(): array
{
    return app(SupplierPayouts::class)->proposals(test()->account, test()->controller);
}

function spConfirm(BankTransaction $transaction, string $invoice): void
{
    app(SupplierPayouts::class)->confirm($transaction->id, $invoice, test()->controller);
}

it('proposes the supplier invoice a payment names and marks it paid only after a confirmation (S-1749)', function () {
    $invoice = $this->bills->add('R-17/2026', 10_000);
    $tx = spPay('100.00', 'Uplata po racunu r-17/2026, hvala');

    expect(spProposals())->toBe([['transaction_id' => $tx->id, 'invoice_id' => $invoice, 'number' => 'R-17/2026', 'supplier' => 'Papir d.o.o.', 'amount_minor' => 10_000]])
        ->and($this->bills->all[$invoice]['paid'])->toBeNull()->and($tx->fresh()->status)->toBe('open');

    spConfirm($tx, $invoice);
    expect($this->bills->all[$invoice]['paid'])->toBe('2026-11-09')->and($tx->fresh()->status)->toBe('matched')
        ->and(BankSupplierPayout::query()->sole()->only(['transaction_id', 'invoice_id', 'payment_id', 'amount_minor', 'confirmed_by']))->toBe(['transaction_id' => $tx->id, 'invoice_id' => $invoice, 'payment_id' => array_key_first($this->bills->payments), 'amount_minor' => 10_000, 'confirmed_by' => $this->controller->id])
        ->and(AuditEntry::query()->where('action', 'bank.supplier_invoice_confirmed')->sole()->contextData())->toEqual(['invoice' => $invoice])
        ->and(spProposals())->toBe([]);
});

it('proposes nothing without the number, with another amount, currency or direction, or when two invoices fit (S-1749)', function () {
    $invoice = $this->bills->add('R-17', 10_000);
    $this->bills->add('USD-1', 5_000, 'USD');
    $this->bills->add('SAME', 7_000);
    $this->bills->add('SAME', 7_000);
    $amountOnly = spPay('100.00', 'Uplata');
    $partOfWord = spPay('100.00', 'Racun R-175');
    $less = spPay('99.99', 'R-17');
    $more = spPay('100.01', 'R-17');
    $received = spPay('100.00', 'R-17', 'CRDT');
    spPay('50.00', 'USD-1');
    $two = spPay('70.00', 'SAME');
    expect(spProposals())->toBe([]);

    foreach ([$amountOnly, $partOfWord, $less, $more, $received, $two] as $tx) {
        expect(fn () => spConfirm($tx, $invoice))->toThrow(ValidationException::class)->and($tx->fresh()->status)->toBe('open');
    }
    expect(BankSupplierPayout::query()->count())->toBe(0)->and($this->bills->all[$invoice]['paid'])->toBeNull();
});

it('proposes no payment that the bank took back or booked for a later day (S-1749)', function () {
    $invoice = $this->bills->add('R-17', 10_000);
    $later = spPay('100.00', 'R-17', day: '2026-11-11');
    expect(spProposals())->toBe([])->and(fn () => spConfirm($later, $invoice))->toThrow(ValidationException::class);

    $this->travelTo('2026-11-12 09:00:00');
    expect(array_column(spProposals(), 'transaction_id'))->toBe([$later->id]);
    spPay('100.00', 'R-17', 'CRDT', true, '2026-11-12');
    expect(spProposals())->toBe([])->and(fn () => spConfirm($later, $invoice))->toThrow(ValidationException::class);
});

it('books a payment once and an invoice once, and only the invoice that is proposed (S-1749)', function () {
    [$a, $b] = [$this->bills->add('A-1', 10_000), $this->bills->add('B-1', 10_000)];
    [$first, $second] = [spPay('100.00', 'A-1'), spPay('100.00', 'A-1 again')];
    expect(spProposals())->toHaveCount(2)->and(fn () => spConfirm($first, $b))->toThrow(ValidationException::class);

    spConfirm($first, $a);
    expect(fn () => spConfirm($first, $a))->toThrow(ValidationException::class)->and(fn () => spConfirm($second, $a))->toThrow(ValidationException::class)
        ->and(BankSupplierPayout::query()->count())->toBe(1)->and($second->fresh()->status)->toBe('open');
});

it('takes a match back, opens both again and keeps the record (S-1749)', function () {
    $invoice = $this->bills->add('A-1', 10_000);
    $tx = spPay('100.00', 'A-1');
    expect(fn () => app(SupplierPayouts::class)->undo($tx->id, $this->controller))->toThrow(ValidationException::class);
    spConfirm($tx, $invoice);

    app(SupplierPayouts::class)->undo($tx->id, $this->controller);
    $record = BankSupplierPayout::query()->sole();
    expect($this->bills->all[$invoice]['paid'])->toBeNull()->and($tx->fresh()->status)->toBe('open')
        ->and($record->reversed_at)->not->toBeNull()->and($record->reversed_by)->toBe($this->controller->id)
        ->and(AuditEntry::query()->where('action', 'bank.supplier_invoice_undone')->count())->toBe(1)
        ->and(fn () => app(SupplierPayouts::class)->undo($tx->id, $this->controller))->toThrow(ValidationException::class)
        ->and(fn () => $record->update(['amount_minor' => 1]))->toThrow(LogicException::class)->and(fn () => $record->delete())->toThrow(LogicException::class);

    spConfirm($tx, $invoice);
    expect(BankSupplierPayout::query()->count())->toBe(2)->and(BankSupplierPayout::query()->whereNull('reversed_at')->count())->toBe(1);
});

it('shows, confirms and takes back on the page of the account (S-1749)', function () {
    $invoice = $this->bills->add('A-1', 10_000);
    $tx = spPay('100.00', 'A-1');
    $page = "/bank/accounts/{$this->account->id}";
    $this->get($page)->assertOk()->assertInertia(fn ($p) => $p->has('supplierPayouts', 1)->where('supplierPayouts.0.invoice_id', $invoice)->where('can.supplier', true)->where('transactions.0.supplier', null));

    $this->post("/bank/transactions/{$tx->id}/supplier-invoice", ['invoice_id' => $invoice])->assertSessionHasNoErrors()->assertRedirect($page);
    $this->get($page)->assertInertia(fn ($p) => $p->has('supplierPayouts', 0)->where('transactions.0.supplier.amount_minor', 10_000)->where('transactions.0.status', 'matched'));
    $this->post("/bank/transactions/{$tx->id}/supplier-invoice/undo")->assertSessionHasNoErrors()->assertRedirect($page);
    expect($this->bills->all[$invoice]['paid'])->toBeNull();
});

it('needs the right to match here and the right on the invoices there (S-1749)', function () {
    $invoice = $this->bills->add('A-1', 10_000);
    $tx = spPay('100.00', 'A-1');
    $refused = function (User $user) use ($tx, $invoice): void {
        $payouts = app(SupplierPayouts::class);
        expect(fn () => $payouts->proposals($this->account, $user))->toThrow(AuthorizationException::class)
            ->and(fn () => $payouts->confirm($tx->id, $invoice, $user))->toThrow(AuthorizationException::class)
            ->and(fn () => $payouts->undo($tx->id, $user))->toThrow(AuthorizationException::class);
        $this->actingAs($user)->post("/bank/transactions/{$tx->id}/supplier-invoice", ['invoice_id' => $invoice])->assertForbidden();
        $this->actingAs($user)->post("/bank/transactions/{$tx->id}/supplier-invoice/undo")->assertForbidden();
        $this->actingAs($user)->get("/bank/accounts/{$this->account->id}")->assertOk()->assertInertia(fn ($p) => $p->has('supplierPayouts', 0)->where('can.supplier', false));
    };
    // May see the bank and match nothing.
    $viewer = User::factory()->withTwoFactor()->create();
    app(RoleManager::class)->assign($viewer, Role::query()->where('key', 'tax_adviser')->firstOrFail());
    app()->forgetScopedInstances();
    $refused($viewer);
    $this->bills->allowed = false;
    $refused($this->controller);
});

it('works as before when nothing answers for supplier invoices (S-1749)', function () {
    app()->bind(SupplierInvoices::class, NoSupplierInvoices::class);
    app()->forgetInstance(SupplierInvoices::class);
    $tx = spPay('100.00', 'A-1');

    $this->get("/bank/accounts/{$this->account->id}")->assertOk()->assertInertia(fn ($p) => $p->has('transactions', 1)->has('supplierPayouts', 0)->where('can.supplier', false)->where('can.match', true));
    $this->post("/bank/transactions/{$tx->id}/supplier-invoice", ['invoice_id' => $tx->id])->assertForbidden();
});
