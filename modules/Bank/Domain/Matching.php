<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Bank\Domain;

use App\Audit\AuditLog;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Invoices\Contracts\InvoicePayments;

/**
 * Matches the payments received to the invoices they pay (S-1728). The system proposes, a person confirms:
 * nothing is booked on an invoice without a confirmation. Money is integer minor units, a payment above what is
 * open stays on the transaction as unallocated, a payment in another currency than the invoice is not matched.
 *
 * @phpstan-type Proposal array{transaction_id: string, invoice_id: string, number: string, customer: string, counterparty: string, rank: string, amount_minor: int, open_minor: int}
 */
final class Matching
{
    private const int LIMIT = 200;

    /** The contract gives at most this many open invoices: with that many the list may be cut, so an amount alone proves nothing. */
    private const int OPEN_LIMIT = 1000;

    public function __construct(private readonly InvoicePayments $invoices, private readonly AuditLog $audit, private readonly TenantContext $tenant) {}

    /**
     * One proposal at most per transaction: the invoice whose number is in the reference and whose open amount is
     * the money received is clear; a number with another amount comes next; an amount alone counts only when it
     * fits exactly one open invoice, the text names no invoice that is known, the payment is not partly matched
     * yet and was not booked before the invoice was issued. A credit the bank took back is never proposed.
     *
     * @return list<Proposal>
     */
    public function proposals(BankAccount $account, ?string $transactionId = null): array
    {
        $open = $this->invoices->open($account->currency);
        $numbers = $this->invoices->numbers();
        $returned = $this->returned($account);
        $transactions = BankTransaction::query()->where('account_id', $account->id)->where('amount_minor', '>', 0)->where('reversal', false)
            ->whereIn('status', ['open', 'partial'])->when($transactionId !== null, fn ($q) => $q->whereKey($transactionId))->orderBy('booked_on')->orderBy('id')->limit(self::LIMIT)->get();
        $allocated = $this->allocated(array_values(array_map(static fn (BankTransaction $t): string => $t->id, $transactions->all())));
        $proposals = [];
        foreach ($transactions as $transaction) {
            $left = $transaction->amount_minor - ($allocated[$transaction->id] ?? 0);
            if ($left <= 0 || isset($returned[$transaction->id])) {
                continue;
            }
            $found = self::propose($transaction, $left, $open, $numbers, isset($allocated[$transaction->id]));
            if ($found !== null) {
                $proposals[] = $found;
            }
        }

        return $proposals;
    }

    /**
     * The credits that the bank took back with a reversal of the same amount on the same day or later, the
     * latest credit first. A match made on such a credit stays as it is: the invoice needs a person's look.
     *
     * @return array<string, true> by transaction id
     */
    public function returned(BankAccount $account): array
    {
        $paired = [];
        foreach (BankTransaction::query()->where('account_id', $account->id)->where('reversal', true)->orderBy('booked_on')->orderBy('id')->limit(self::LIMIT)->get() as $reversal) {
            $credit = BankTransaction::query()->where('account_id', $account->id)->where('reversal', false)->where('amount_minor', abs($reversal->amount_minor))
                ->where('booked_on', '<=', $reversal->booked_on->toDateString())->whereNotIn('id', array_keys($paired) ?: [''])->orderByDesc('booked_on')->orderByDesc('id')->first();
            if ($credit !== null) {
                $paired[$credit->id] = true;
            }
        }

        return $paired;
    }

    /**
     * @param  list<array{id: string, number: string, customer: string, issue_date: string, open_minor: int, ...}>  $open
     * @param  list<string>  $numbers
     * @return Proposal|null
     */
    private static function propose(BankTransaction $transaction, int $left, array $open, array $numbers, bool $partly): ?array
    {
        $text = (string) $transaction->reference;
        $named = static fn (string $number): bool => $number !== '' && preg_match('/(?<![A-Za-z0-9])'.preg_quote($number, '/').'(?![A-Za-z0-9])/i', $text) === 1;
        $best = null;
        foreach ($open as $invoice) {
            if ($invoice['open_minor'] <= 0 || ! $named($invoice['number'])) {
                continue;
            }
            $rank = $invoice['open_minor'] === $left ? 'clear' : 'number';
            if ($best === null || ($rank === 'clear' && $best['rank'] !== 'clear')) {
                $best = self::row($transaction, $invoice, $rank, min($left, $invoice['open_minor']));
            }
        }
        if ($best !== null) {
            return $best;
        }
        if ($partly || count($open) >= self::OPEN_LIMIT) {
            return null;
        }
        foreach ($numbers as $number) {
            if ($named($number)) {
                return null;
            }
        }
        $same = array_values(array_filter($open, static fn (array $i): bool => $i['open_minor'] === $left && $i['issue_date'] <= $transaction->booked_on->toDateString()));
        $sameAmount = array_filter($open, static fn (array $i): bool => $i['open_minor'] === $left);

        return count($sameAmount) === 1 && count($same) === 1 ? self::row($transaction, $same[0], 'amount', $left) : null;
    }

    /**
     * @param  array{id: string, number: string, customer: string, open_minor: int, ...}  $invoice
     * @return Proposal
     */
    private static function row(BankTransaction $transaction, array $invoice, string $rank, int $amount): array
    {
        return ['transaction_id' => $transaction->id, 'invoice_id' => $invoice['id'], 'number' => $invoice['number'], 'customer' => $invoice['customer'], 'counterparty' => (string) $transaction->counterparty_name, 'rank' => $rank, 'amount_minor' => $amount, 'open_minor' => $invoice['open_minor']];
    }

    /**
     * Confirms what the person agreed to: some invoices and the part of the transaction each one is paid with.
     *
     * @param  list<array{invoice_id: string, amount_minor: int}>  $allocations
     * @param  array<string, string>  $ranks  the rank of the proposal per invoice id, 'manual' where there was none
     */
    public function confirm(string $transactionId, array $allocations, array $ranks, User $by): void
    {
        DB::transaction(function () use ($transactionId, $allocations, $ranks, $by): void {
            $transaction = BankTransaction::query()->lockForUpdate()->findOrFail($transactionId);
            if ($transaction->amount_minor <= 0 || $transaction->reversal || ! in_array($transaction->status, ['open', 'partial'], true)) {
                throw ValidationException::withMessages(['transaction' => __('bank:matching.not_open')]);
            }
            if (isset($this->returned(BankAccount::query()->findOrFail($transaction->account_id))[$transaction->id])) {
                throw ValidationException::withMessages(['transaction' => __('bank:matching.returned')]);
            }
            // A booked day in the future cannot be a day of payment.
            if ($transaction->booked_on->toDateString() > now($this->tenant->current()->timezone)->toDateString()) {
                throw ValidationException::withMessages(['transaction' => __('bank:matching.future')]);
            }
            // The same order everywhere, so that two confirmations at once cannot wait for each other.
            usort($allocations, static fn (array $x, array $y): int => $x['invoice_id'] <=> $y['invoice_id']);
            $sum = 0;
            $ids = [];
            foreach ($allocations as $a) {
                if ($a['amount_minor'] <= 0 || in_array($a['invoice_id'], $ids, true)) {
                    throw ValidationException::withMessages(['amount' => __('bank:matching.amount')]);
                }
                $ids[] = $a['invoice_id'];
                $sum += $a['amount_minor'];
            }
            $left = $transaction->amount_minor - ($this->allocated([$transaction->id])[$transaction->id] ?? 0);
            if ($allocations === [] || $sum > $left) {
                throw ValidationException::withMessages(['amount' => __('bank:matching.amount')]);
            }
            $open = [];
            foreach ($this->invoices->open($transaction->currency) as $invoice) {
                $open[$invoice['id']] = $invoice;
            }
            $note = 'Bank '.($transaction->bank_ref ?? $transaction->booked_on->toDateString());
            foreach ($allocations as $a) {
                $invoice = $open[$a['invoice_id']] ?? throw ValidationException::withMessages(['invoice' => __('bank:matching.invoice_gone')]);
                if ($a['amount_minor'] > $invoice['open_minor']) {
                    throw ValidationException::withMessages(['amount' => __('bank:matching.amount')]);
                }
                $payment = $this->invoices->record($invoice['id'], $transaction->currency, $transaction->booked_on->toDateString(), $a['amount_minor'], $note, $by);
                BankMatch::query()->create(['transaction_id' => $transaction->id, 'invoice_id' => $invoice['id'], 'payment_id' => $payment, 'amount_minor' => $a['amount_minor'], 'rank' => $ranks[$invoice['id']] ?? 'manual', 'confirmed_on' => now($this->tenant->current()->timezone)->toDateString(), 'confirmed_by' => $by->id]);
            }
            $transaction->update(['status' => $sum === $left ? 'matched' : 'partial']);
            $this->audit->record('bank.match_confirmed', $transaction, ['invoices' => array_map(static fn (array $a): array => ['id' => $a['invoice_id'], 'amount_minor' => $a['amount_minor'], 'rank' => $ranks[$a['invoice_id']] ?? 'manual'], $allocations), 'amount_minor' => $sum], $by);
        }, 3);
    }

    /** A credit that is no payment of an invoice (a loan, a return) is set aside; only one without a match. */
    public function ignore(string $transactionId, User $by): void
    {
        DB::transaction(function () use ($transactionId, $by): void {
            $transaction = BankTransaction::query()->lockForUpdate()->findOrFail($transactionId);
            if ($transaction->status !== 'open' || $transaction->amount_minor <= 0) {
                throw ValidationException::withMessages(['transaction' => __('bank:matching.not_open')]);
            }
            $transaction->update(['status' => 'ignored', 'ignore_reason' => 'not_invoice']);
            $this->audit->record('bank.transaction_ignored', $transaction, ['amount_minor' => $transaction->amount_minor], $by);
        }, 3);
    }

    /** Takes a confirmed match back with a negative payment; both stay in the history. */
    public function undo(string $matchId, User $by): void
    {
        DB::transaction(function () use ($matchId, $by): void {
            $match = BankMatch::query()->lockForUpdate()->findOrFail($matchId);
            $transaction = BankTransaction::query()->lockForUpdate()->findOrFail($match->transaction_id);
            if ($match->reversed_at !== null) {
                throw ValidationException::withMessages(['match' => __('bank:matching.already_undone')]);
            }
            $today = now($this->tenant->current()->timezone);
            $payment = $this->invoices->record($match->invoice_id, $transaction->currency, $today->toDateString(), -$match->amount_minor, 'Bank '.($transaction->bank_ref ?? $transaction->booked_on->toDateString()).' undone', $by);
            $match->update(['reversed_at' => $today, 'reversed_by' => $by->id, 'reversal_payment_id' => $payment]);
            $left = $transaction->amount_minor - ($this->allocated([$transaction->id])[$transaction->id] ?? 0);
            $transaction->update(['status' => $left === $transaction->amount_minor ? 'open' : 'partial']);
            $this->audit->record('bank.match_undone', $transaction, ['match' => $match->id, 'invoice' => $match->invoice_id, 'payment' => $match->payment_id, 'reversal_payment' => $payment, 'amount_minor' => $match->amount_minor], $by);
        }, 3);
    }

    /**
     * The part of each transaction that is paid out to invoices now.
     *
     * @param  list<string>  $ids
     * @return array<string, int>
     */
    public function allocated(array $ids): array
    {
        $sums = [];
        foreach (BankMatch::query()->whereIn('transaction_id', $ids)->whereNull('reversed_at')->get(['transaction_id', 'amount_minor']) as $m) {
            $sums[$m->transaction_id] = ($sums[$m->transaction_id] ?? 0) + $m->amount_minor;
        }

        return $sums;
    }
}
