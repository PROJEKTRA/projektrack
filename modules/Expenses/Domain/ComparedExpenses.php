<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Expenses\Domain;

use App\Authorization\Permissions;
use App\Models\ApiToken;
use App\Models\User;
use App\Modules\TenantModules;
use Illuminate\Database\Eloquent\Builder;
use Modules\Expenses\Contracts\ExpenseCosts;

final readonly class ComparedExpenses implements ExpenseCosts
{
    public function __construct(private TenantModules $modules, private Permissions $permissions) {}

    public function visible(User $by): bool
    {
        return $this->modules->isEnabled('expenses') && $this->permissions->allows($by, 'expenses.approve')
            // A token for the invoices of suppliers only does not reach the expenses of people through them.
            && (! $by->currentAccessToken() instanceof ApiToken || $by->tokenCan('expenses:read'));
    }

    public function alike(User $by, int $minor, string $currency, string $from, string $to, array $also = []): array
    {
        if (! $this->visible($by)) {
            return [];
        }
        $expenses = Expense::query()->where(fn (Builder $q) => $q
            ->where(fn (Builder $q) => $q->where('status', 'approved')->where('currency', $currency)->where('amount_minor', $minor)->whereDate('spent_on', '>=', $from)->whereDate('spent_on', '<=', $to))
            // One given back and changed is a draft of its owner again.
            ->orWhere(fn (Builder $q) => $q->whereIn('id', $also)->where('status', '!=', 'draft')))->orderBy('spent_on')->orderBy('id')->get(['id', 'user_id', 'spent_on', 'description', 'amount_minor', 'currency']);
        $names = User::query()->whereIn('id', $expenses->pluck('user_id')->unique()->values())->get()->keyBy('id');

        return array_values($expenses->map(fn (Expense $e): array => ['id' => $e->id, 'spent_on' => $e->spent_on->toDateString(), 'person' => $names->get($e->user_id)->name ?? '', 'description' => $e->description, 'amount_minor' => $e->amount_minor, 'currency' => $e->currency])->all());
    }

    public function passedOn(array $ids): array
    {
        return $ids === [] || ! $this->modules->isEnabled('expenses') ? [] : array_values(array_filter(Expense::query()->whereIn('id', $ids)->where('status', 'approved')->where('rebillable', true)->pluck('id')->all(), is_string(...)));
    }
}
