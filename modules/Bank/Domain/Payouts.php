<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Bank\Domain;

use App\Audit\AuditLog;
use App\Models\User;
use App\Modules\TenantModules;
use App\Support\Iban;
use App\Tenancy\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\Expenses\Contracts\ExpensePayouts;

/**
 * Matches the money paid out to the expenses it pays back (S-1728). The system proposes, a person confirms:
 * no expense is marked without a confirmation. One transaction pays the expenses of one person, and they add up
 * to it exactly, in the currency of the account; nothing is paid in part.
 *
 * Which expenses: the ones approved by the booked day, the first approved first, as many as add up to the amount
 * (all that are open, or what was open when the transfer file was made); else a single one of exactly that amount.
 * Who: "clear" when the money went to the account the person saved, "name" when the bank names the person, and
 * "amount" when only the sum of everything open of exactly one person fits. Two people at the same rank give nothing.
 *
 * @phpstan-import-type Unpaid from ExpensePayouts
 *
 * @phpstan-type PayoutProposal array{transaction_id: string, user_id: string, name: string, rank: string, amount_minor: int, count: int, expense_ids: list<string>}
 */
final class Payouts
{
    /** Debits stay open for good when they pay no expense, so the latest ones are looked at. */
    private const int LIMIT = 500;

    public function __construct(private readonly ExpensePayouts $expenses, private readonly Matching $matching, private readonly AuditLog $audit, private readonly TenantContext $tenant, private readonly TenantModules $modules) {}

    /** The right to match here and the right to mark expenses paid there are both needed. */
    public function allowed(User $by): bool
    {
        return $by->can('bank.match') && $this->modules->isEnabled('expenses') && $this->expenses->allowed($by);
    }

    /** @return list<PayoutProposal> one at most per transaction */
    public function proposals(BankAccount $account, User $by, ?string $transactionId = null): array
    {
        $this->authorize($by);
        $unpaid = $this->expenses->unpaid($by, $account->currency);
        if ($unpaid === []) {
            return [];
        }
        // A payment before the first approval pays none of them.
        $transactions = BankTransaction::query()->where('account_id', $account->id)->where('amount_minor', '<', 0)->where('reversal', false)->where('status', 'open')
            ->whereDate('booked_on', '>=', min(array_column($unpaid, 'approved_on')))->whereDate('booked_on', '<=', $this->today())
            ->when($transactionId !== null, fn ($q) => $q->whereKey($transactionId))->orderByDesc('booked_on')->orderByDesc('id')->limit(self::LIMIT)->get();
        $ibans = [];
        foreach ($transactions as $transaction) {
            if (($iban = $transaction->counterpartyIban()) !== null) {
                $ibans[$transaction->id] = Iban::plain($iban);
            }
        }
        $owners = $this->expenses->owners(array_values(array_unique($ibans)), $by);
        $returned = $this->matching->returned($account);
        $people = [];
        foreach ($unpaid as $expense) {
            $people[$expense['user_id']][] = $expense;
        }
        $proposals = [];
        foreach ($transactions as $transaction) {
            if (isset($returned[$transaction->id])) {
                continue;
            }
            $iban = $ibans[$transaction->id] ?? null;
            $found = self::propose($transaction, $people, $iban, $iban === null ? [] : ($owners[$iban] ?? []));
            if ($found !== null) {
                $proposals[] = $found;
            }
        }

        return $proposals;
    }

    /**
     * Confirms what the person saw: the expenses must still be the ones the system proposes for the transaction.
     *
     * @param  list<string>  $expenseIds
     */
    public function confirm(string $transactionId, array $expenseIds, User $by): void
    {
        $this->authorize($by);
        DB::transaction(function () use ($transactionId, $expenseIds, $by): void {
            $transaction = BankTransaction::query()->lockForUpdate()->findOrFail($transactionId);
            if ($transaction->amount_minor >= 0 || $transaction->reversal || $transaction->status !== 'open') {
                throw ValidationException::withMessages(['transaction' => __('bank:matching.not_open')]);
            }
            $account = BankAccount::query()->findOrFail($transaction->account_id);
            if (isset($this->matching->returned($account)[$transaction->id])) {
                throw ValidationException::withMessages(['transaction' => __('bank:payout.returned')]);
            }
            if ($transaction->booked_on->toDateString() > $this->today()) {
                throw ValidationException::withMessages(['transaction' => __('bank:matching.future')]);
            }
            $proposal = $this->proposals($account, $by, $transaction->id)[0] ?? null;
            $seen = $expenseIds;
            $now = $proposal['expense_ids'] ?? [];
            sort($seen);
            sort($now);
            if ($proposal === null || $seen !== $now) {
                throw ValidationException::withMessages(['expense_ids' => __('bank:payout.changed')]);
            }
            $paid = $this->expenses->pay($now, $transaction->currency, -$transaction->amount_minor, $transaction->booked_on->toDateString(), 'Bank '.($transaction->bank_ref ?? $transaction->booked_on->toDateString()), $by);
            foreach ($paid as $p) {
                BankPayout::query()->create([...$p, 'transaction_id' => $transaction->id, 'rank' => $proposal['rank'], 'confirmed_on' => $this->today(), 'confirmed_by' => $by->id]);
            }
            $transaction->update(['status' => 'matched']);
            $this->audit->record('bank.payout_confirmed', $transaction, ['person' => $proposal['user_id'], 'expenses' => $now, 'count' => count($now), 'rank' => $proposal['rank']], $by);
        }, 3);
    }

    /** Takes the whole payout of a transaction back; the record stays, the expenses are open again. */
    public function undo(string $transactionId, User $by): void
    {
        $this->authorize($by);
        DB::transaction(function () use ($transactionId, $by): void {
            $transaction = BankTransaction::query()->lockForUpdate()->findOrFail($transactionId);
            $rows = BankPayout::query()->where('transaction_id', $transaction->id)->whereNull('reversed_at')->lockForUpdate()->get();
            if ($rows->isEmpty()) {
                throw ValidationException::withMessages(['transaction' => __('bank:matching.already_undone')]);
            }
            $payments = [];
            foreach ($rows as $row) {
                $payments[$row->expense_id] = $row->payment_id;
            }
            $this->expenses->unpay($payments, 'Bank match taken back', $by);
            foreach ($rows as $row) {
                $row->update(['reversed_at' => now(), 'reversed_by' => $by->id]);
            }
            $transaction->update(['status' => 'open']);
            $this->audit->record('bank.payout_undone', $transaction, ['expenses' => array_keys($payments), 'count' => count($payments)], $by);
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

    /**
     * @param  array<string, list<Unpaid>>  $people  the open expenses per person, the first approved first
     * @param  list<string>  $owners  who saved the account the money went to
     * @return PayoutProposal|null
     */
    private static function propose(BankTransaction $transaction, array $people, ?string $iban, array $owners): ?array
    {
        $amount = -$transaction->amount_minor;
        $day = $transaction->booked_on->toDateString();
        $found = ['clear' => [], 'name' => [], 'amount' => []];
        // Once the payment points at somebody, the amount of somebody else says nothing.
        $pointed = $owners !== [];
        foreach ($people as $userId => $all) {
            $open = array_values(array_filter($all, static fn (array $e): bool => $e['approved_on'] <= $day));
            if ($open === []) {
                continue;
            }
            $account = in_array($userId, $owners, true);
            $named = self::named($transaction, [$open[0]['name'], (string) $open[0]['holder']]);
            $pointed = $pointed || $named;
            if ($account || $named) {
                $set = self::adding($open, $amount);
                if ($set !== []) {
                    $found[$account ? 'clear' : 'name'][] = [$open[0], $set];
                }
            } elseif (($iban === null || $open[0]['holder'] === null) && array_sum(array_column($open, 'amount_minor')) === $amount) {
                $found['amount'][] = [$open[0], array_column($open, 'id')];
            }
        }
        if ($pointed) {
            $found['amount'] = [];
        }
        foreach ($found as $rank => $matches) {
            if ($matches !== []) {
                [$first, $ids] = $matches[0];

                return count($matches) > 1 ? null : ['transaction_id' => $transaction->id, 'user_id' => $first['user_id'], 'name' => $first['name'], 'rank' => $rank, 'amount_minor' => $amount, 'count' => count($ids), 'expense_ids' => $ids];
            }
        }

        return null;
    }

    /**
     * The first approved ones that add up exactly, else one of exactly that amount.
     *
     * @param  list<Unpaid>  $open
     * @return list<string>
     */
    private static function adding(array $open, int $amount): array
    {
        $sum = 0;
        $ids = [];
        foreach ($open as $expense) {
            $sum += $expense['amount_minor'];
            $ids[] = $expense['id'];
            if ($sum === $amount) {
                return $ids;
            }
        }
        foreach ($open as $expense) {
            if ($expense['amount_minor'] === $amount) {
                return [$expense['id']];
            }
        }

        return [];
    }

    /**
     * The bank names the person as the other side, or the text holds the full name. Accents and punctuation do not count.
     *
     * @param  list<string>  $names
     */
    private static function named(BankTransaction $transaction, array $names): bool
    {
        $words = static fn (string $text): string => trim((string) preg_replace('/[^a-z0-9]+/', ' ', strtolower(Str::ascii($text))));
        $other = $words((string) $transaction->counterparty_name);
        $text = ' '.$words((string) $transaction->reference).' ';
        foreach (array_map($words, $names) as $name) {
            // A single word in the text is too little to name a person.
            if ($name !== '' && ($name === $other || (str_contains($name, ' ') && str_contains($text, " {$name} ")))) {
                return true;
            }
        }

        return false;
    }
}
