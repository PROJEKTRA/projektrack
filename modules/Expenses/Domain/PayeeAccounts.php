<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Expenses\Domain;

use App\Audit\AuditLog;
use App\Models\User;
use App\Support\Iban;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Validation\ValidationException;
use Modules\Expenses\Contracts\ExpensePayables;

/**
 * Accounts for paying back expenses and the list of what is open to pay (S-1730). A person sets the own account;
 * who may pay back sets it for others. Nobody reads an IBAN here: it goes only into a transfer file.
 */
class PayeeAccounts implements ExpensePayables
{
    public function __construct(private readonly Expenses $expenses, private readonly AuditLog $audit) {}

    public function set(User $target, string $holder, string $iban, User $by): void
    {
        abort_unless($by->id === $target->id ? $by->can('expenses.submit') : $this->expenses->mayPayBack($by), 403);
        $holder = trim($holder);
        if ($holder === '' || mb_strlen($holder) > 70) {
            throw ValidationException::withMessages(['holder' => __('expenses:payee.holder_invalid')]);
        }
        if (! Iban::valid($iban)) {
            throw ValidationException::withMessages(['iban' => __('expenses:payee.iban_invalid')]);
        }
        $before = ($old = PayeeAccount::query()->where('user_id', $target->id)->first()) === null ? null : substr($old->iban(), -4);
        PayeeAccount::query()->updateOrCreate(['user_id' => $target->id], ['holder' => $holder, 'iban_enc' => Crypt::encryptString(Iban::plain($iban))]);
        $this->audit->record('expenses.payee_account_set', null, ['user' => $target->id, 'before' => $before, 'after' => substr(Iban::plain($iban), -4)], $by);
    }

    public function forget(User $target, User $by): void
    {
        abort_unless($by->id === $target->id ? $by->can('expenses.submit') : $this->expenses->mayPayBack($by), 403);
        if (PayeeAccount::query()->where('user_id', $target->id)->delete() > 0) {
            $this->audit->record('expenses.payee_account_removed', null, ['user' => $target->id], $by);
        }
    }

    /** The account of the person is shown masked: the last four characters. */
    public function masked(User $target): ?string
    {
        $row = PayeeAccount::query()->where('user_id', $target->id)->first();

        return $row === null ? null : str_repeat('•', max(0, strlen($row->iban()) - 4)).substr($row->iban(), -4);
    }

    public function allowed(User $by): bool
    {
        return $this->expenses->mayPayBack($by);
    }

    public function open(User $by, bool $withIban = false): array
    {
        abort_unless($this->expenses->mayPayBack($by), 403);
        $rows = $this->expenses->decidableBy($by)->where('status', 'approved')->whereDoesntHave('payment')->get(['user_id', 'currency', 'amount_minor', 'decided_at', 'approved_at']);
        $names = User::query()->whereIn('id', $rows->pluck('user_id')->unique()->values())->pluck('name', 'id');
        $accounts = PayeeAccount::query()->whereIn('user_id', $rows->pluck('user_id')->unique()->values())->get()->keyBy('user_id');
        $out = [];
        foreach ($rows->groupBy(fn (Expense $e): string => $e->user_id.'|'.$e->currency) as $group) {
            $first = $group->first();
            if ($first === null) {
                continue;
            }
            $account = $accounts->get($first->user_id);
            $out[] = ['user_id' => $first->user_id, 'name' => (is_string($name = $names->get($first->user_id)) ? $name : ''), 'currency' => $first->currency, 'amount_minor' => $group->sum(fn (Expense $e): int => $e->amount_minor), 'count' => $group->count(), 'holder' => $account?->holder, 'iban' => $withIban ? $account?->iban() : ($account === null ? null : ''), 'country' => $account === null ? null : substr($account->iban(), 0, 2), 'changed' => $account !== null && $account->updated_at?->isAfter(now()->subDays(7)) === true,
                // When the oldest of these expenses was approved: a transfer file made since then held it.
                'since' => $group->map(fn (Expense $e): ?string => ($e->approved_at ?? $e->decided_at)?->toIso8601String())->filter()->min()];
        }
        usort($out, fn (array $a, array $b): int => [$a['name'], $a['currency']] <=> [$b['name'], $b['currency']]);

        return $out;
    }
}
