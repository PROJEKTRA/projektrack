<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Expenses\Domain;

use App\Domain\Money\Amount;
use App\Models\User;
use App\Privacy\PersonalRecords;
use App\Support\Lists;
use Modules\Projects\Contracts\ProjectDirectory;

/** Expenses of a person (S-1765, S-1766): they belong to the accounts and stay; the bank account goes. */
final readonly class PersonalExpenses implements PersonalRecords
{
    public function __construct(private ProjectDirectory $projects) {}

    public function area(): string
    {
        return 'expenses';
    }

    public function export(User $person): array
    {
        $expenses = Expense::query()->with(['payment', 'undonePayments'])->where('user_id', $person->id)->orderBy('spent_on')->orderBy('id')->get();
        $projects = $this->projects->projects(Lists::strings($expenses->pluck('project_id')->unique()->values()));

        return [
            'expenses' => array_values($expenses->map(fn (Expense $e): array => [
                'day' => $e->spent_on->toDateString(), 'kind' => $e->type, 'text' => $e->description, 'amount' => Amount::decimal($e->amount_minor, $e->currency), 'tax' => Amount::decimal($e->tax_minor, $e->currency), 'currency' => $e->currency,
                'project' => isset($projects[$e->project_id]) ? "{$projects[$e->project_id]['number']} {$projects[$e->project_id]['name']}" : null, 'state' => $e->status, 'returned_because' => $e->reject_reason, 'paid_back_on' => $e->payment?->paid_back_on->toDateString(),
                'quantity' => $e->quantity, 'rate' => $e->unit_rate, 'approved' => $e->approved_at?->toIso8601ZuluString(), 'payment' => $e->payment?->reference, 'has_receipt' => $e->receipt_id !== null,
                'payments_undone' => array_values($e->undonePayments->map(fn (UndoneExpensePayment $p): array => ['paid_back_on' => $p->paid_back_on->toDateString(), 'payment' => $p->reference, 'undone' => $p->undone_at->toIso8601ZuluString(), 'because' => $p->reason])->all()),
            ])->all()),
            'bank_account' => array_values(PayeeAccount::query()->where('user_id', $person->id)->get()->map(fn (PayeeAccount $a): array => ['holder' => $a->holder, 'iban' => $a->iban()])->all()),
        ];
    }

    public function open(User $person): array
    {
        $mine = Expense::query()->where('user_id', $person->id);
        $open = [];
        foreach ([
            ['open', true, (clone $mine)->where(fn ($q) => $q->where('status', 'submitted')->orWhere(fn ($q) => $q->where('status', 'approved')->whereDoesntHave('payment')))->count()],
            ['left', false, (clone $mine)->whereIn('status', Expense::EDITABLE)->count()],
        ] as [$what, $waits, $count]) {
            if ($count > 0) {
                $open[] = ['text' => __("expenses:privacy.{$what}", ['count' => $count]), 'waits' => $waits];
            }
        }

        return $open;
    }

    public function forget(User $person, string $former): void
    {
        PayeeAccount::query()->where('user_id', $person->id)->delete();
    }
}
