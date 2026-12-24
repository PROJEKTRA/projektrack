<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Expenses\Domain;

use App\Models\User;
use App\Support\Iban;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Expenses\Contracts\ExpensePayouts;

/**
 * Paying back expenses as seen in the bank (S-1728). The marking itself is the one of the approvals screen
 * (Expenses::payBack), so its rights, checks and audit hold here too.
 */
class Payouts implements ExpensePayouts
{
    public function __construct(private readonly Expenses $expenses, private readonly TenantContext $tenant) {}

    public function allowed(User $by): bool
    {
        return $this->expenses->mayPayBack($by);
    }

    public function unpaid(User $by, string $currency): array
    {
        abort_unless($this->allowed($by), 403);
        $rows = $this->expenses->decidableBy($by)->where('status', 'approved')->where('currency', $currency)->whereDoesntHave('payment')
            ->orderBy('decided_at')->orderBy('id')->get(['id', 'user_id', 'amount_minor', 'decided_at', 'approved_at']);
        $people = $rows->pluck('user_id')->unique()->values();
        $names = User::query()->whereIn('id', $people)->pluck('name', 'id');
        $holders = PayeeAccount::query()->whereIn('user_id', $people)->pluck('holder', 'user_id');
        $zone = $this->tenant->current()->timezone;

        return array_values($rows->map(fn (Expense $e): array => [
            'id' => $e->id,
            'user_id' => $e->user_id,
            'name' => is_string($name = $names->get($e->user_id)) ? $name : '',
            'holder' => is_string($holder = $holders->get($e->user_id)) ? $holder : null,
            'amount_minor' => $e->amount_minor,
            // The same day that "payBack" compares a day of payment with.
            'approved_on' => ($e->decided_at ?? $e->approved_at)?->clone()->setTimezone($zone)->toDateString() ?? '',
        ])->all());
    }

    public function owners(array $ibans, User $by): array
    {
        abort_unless($this->allowed($by), 403);
        if ($ibans === []) {
            return [];
        }
        $wanted = array_flip(array_map(Iban::plain(...), $ibans));
        $owners = [];
        foreach (PayeeAccount::query()->orderBy('user_id')->get() as $account) {
            $iban = $account->iban();
            if (isset($wanted[$iban])) {
                $owners[$iban][] = $account->user_id;
            }
        }

        return $owners;
    }

    public function pay(array $ids, string $currency, int $totalMinor, string $on, string $reference, User $by): array
    {
        abort_unless($this->allowed($by), 403);

        return DB::transaction(function () use ($ids, $currency, $totalMinor, $on, $reference, $by): array {
            $rows = $this->expenses->decidableBy($by)->where('status', 'approved')->where('currency', $currency)->whereIn('id', $ids)->whereDoesntHave('payment')->lockForUpdate()->get();
            if ($ids === [] || $rows->count() !== count($ids) || $rows->sum(fn (Expense $e): int => $e->amount_minor) !== $totalMinor) {
                throw ValidationException::withMessages(['ids' => __('expenses:errors.payout_changed')]);
            }
            $this->expenses->payBack($by, $ids, $on, $reference);
            $payments = ExpensePayment::query()->whereIn('expense_id', $ids)->pluck('id', 'expense_id');

            return array_values($rows->map(fn (Expense $e): array => ['expense_id' => $e->id, 'payment_id' => is_string($id = $payments->get($e->id)) ? $id : '', 'amount_minor' => $e->amount_minor])->all());
        }, 3);
    }

    public function unpay(array $payments, string $reason, User $by): void
    {
        abort_unless($this->allowed($by), 403);

        DB::transaction(function () use ($payments, $reason, $by): void {
            // The expenses are locked first, so no other request changes a mark between the look and the removal.
            Expense::query()->whereIn('id', array_keys($payments))->lockForUpdate()->get(['id']);
            $still = array_values(ExpensePayment::query()->whereIn('id', array_values($payments))->lockForUpdate()->get()->map(fn (ExpensePayment $p): string => $p->expense_id)->all());
            if ($still === []) {
                return;
            }
            // All of them or none: a mark the user may not decide on stays, and then the match stays too.
            if ($this->expenses->undoPayBack($by, $still, $reason) !== count($still)) {
                throw ValidationException::withMessages(['ids' => __('expenses:errors.none_undo')]);
            }
        }, 3);
    }
}
