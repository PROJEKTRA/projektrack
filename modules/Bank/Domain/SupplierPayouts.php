<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Bank\Domain;

use App\Audit\AuditLog;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Bank\Contracts\SupplierInvoices;

/**
 * Matches the money paid out to the invoice of a supplier it pays (S-1749). The system proposes, a person
 * confirms: nothing is marked paid without it. Proposed is the one invoice whose number the payment names and
 * whose whole open amount it is, in the currency of the account; the amount alone never proposes, and where two
 * invoices fit, none is.
 *
 * @phpstan-type SupplierProposal array{transaction_id: string, invoice_id: string, number: string, supplier: string, amount_minor: int}
 */
final class SupplierPayouts
{
    /** Debits stay open for good when they pay no invoice, so the latest ones are looked at. */
    private const int LIMIT = 500;

    public function __construct(private readonly SupplierInvoices $invoices, private readonly Matching $matching, private readonly AuditLog $audit, private readonly TenantContext $tenant) {}

    /** The right to match here and the right on the invoices there are both needed. */
    public function allowed(User $by): bool
    {
        return $by->can('bank.match') && $this->invoices->allowed($by);
    }

    /** @return list<SupplierProposal> one at most per transaction */
    public function proposals(BankAccount $account, User $by, ?string $transactionId = null): array
    {
        $this->authorize($by);
        $unpaid = $this->invoices->unpaid($by, $account->currency);
        if ($unpaid === []) {
            return [];
        }
        $transactions = BankTransaction::query()->where('account_id', $account->id)->where('amount_minor', '<', 0)->where('reversal', false)->where('status', 'open')->whereNotNull('reference')
            ->whereDate('booked_on', '<=', $this->today())->when($transactionId !== null, fn ($q) => $q->whereKey($transactionId))->orderByDesc('booked_on')->orderByDesc('id')->limit(self::LIMIT)->get();
        // All texts at once first: most of the invoices are named by none of them.
        $texts = $transactions->implode('reference', "\n");
        $named = array_values(array_filter($unpaid, static fn (array $i): bool => Matching::names($texts, $i['number'])));
        $due = $named === [] ? [] : $this->invoices->due($by, array_column($named, 'id'));
        $returned = $this->matching->returned($account);
        $proposals = [];
        foreach ($transactions as $transaction) {
            $amount = -$transaction->amount_minor;
            $fits = array_values(array_filter($named, static fn (array $i): bool => ($due[$i['id']] ?? 0) === $amount && Matching::names((string) $transaction->reference, $i['number'])));
            if (count($fits) === 1 && ! isset($returned[$transaction->id])) {
                $proposals[] = ['transaction_id' => $transaction->id, 'invoice_id' => $fits[0]['id'], 'number' => $fits[0]['number'], 'supplier' => $fits[0]['supplier'], 'amount_minor' => $amount];
            }
        }

        return $proposals;
    }

    /** Confirms what the person saw: it must still be the invoice the system proposes for the transaction. */
    public function confirm(string $transactionId, string $invoiceId, User $by): void
    {
        $this->authorize($by);
        DB::transaction(function () use ($transactionId, $invoiceId, $by): void {
            $transaction = BankTransaction::query()->lockForUpdate()->findOrFail($transactionId);
            // Open, a debit, not booked for a later day and not taken back by the bank: all of it is asked again here.
            $proposal = $this->proposals(BankAccount::query()->findOrFail($transaction->account_id), $by, $transaction->id)[0] ?? null;
            if ($proposal === null || $proposal['invoice_id'] !== $invoiceId) {
                throw ValidationException::withMessages(['invoice_id' => __('bank:supplier.changed')]);
            }
            $payment = $this->invoices->pay($invoiceId, $transaction->currency, $proposal['amount_minor'], $transaction->booked_on->toDateString(), $by);
            BankSupplierPayout::query()->create(['transaction_id' => $transaction->id, 'invoice_id' => $invoiceId, 'payment_id' => $payment, 'amount_minor' => $proposal['amount_minor'], 'confirmed_on' => $this->today(), 'confirmed_by' => $by->id]);
            $transaction->update(['status' => 'matched']);
            $this->audit->record('bank.supplier_invoice_confirmed', $transaction, ['invoice' => $invoiceId], $by);
        }, 3);
    }

    /** Takes the match back: the invoice is open again, both records stay. */
    public function undo(string $transactionId, User $by): void
    {
        $this->authorize($by);
        DB::transaction(function () use ($transactionId, $by): void {
            $transaction = BankTransaction::query()->lockForUpdate()->findOrFail($transactionId);
            $row = BankSupplierPayout::query()->where('transaction_id', $transaction->id)->whereNull('reversed_at')->lockForUpdate()->first();
            if ($row === null) {
                throw ValidationException::withMessages(['transaction' => __('bank:matching.already_undone')]);
            }
            $this->invoices->takeBack($row->payment_id, $by);
            $row->update(['reversed_at' => now(), 'reversed_by' => $by->id]);
            $transaction->update(['status' => 'open']);
            $this->audit->record('bank.supplier_invoice_undone', $transaction, ['invoice' => $row->invoice_id], $by);
        }, 3);
    }

    private function authorize(User $by): void
    {
        if (! $this->allowed($by)) {
            throw new AuthorizationException;
        }
    }

    private function today(): string
    {
        return now($this->tenant->current()->timezone)->toDateString();
    }
}
