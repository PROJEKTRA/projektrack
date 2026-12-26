<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Projects\Domain;

use App\Models\User;
use Modules\Projects\Contracts\RebilledExpenses;
use Modules\Projects\Contracts\WorkValues;

/**
 * What is used of the budget of money of a contract (S-1826): the value of the approved time booked on it at the
 * frozen rates, and the approved expenses the customer pays. An expense belongs to a project, so it counts at a
 * contract only where the project has no other; otherwise it is named, never guessed.
 */
final readonly class MoneyBudget
{
    public function __construct(private WorkValues $values, private RebilledExpenses $expenses) {}

    /** Whether a person sees values in the project; the budget of the project is a right of its own. */
    public function sees(User $user, string $projectId): bool
    {
        return $this->values->sees($user, $projectId)['sales'];
    }

    /** @return array{expenses_minor: int, expenses_not_counted: int} the same for every contract of the project */
    public function expenses(string $projectId, string $currency): array
    {
        $found = $this->expenses->approved($projectId, $currency);

        return Contract::query()->where('project_id', $projectId)->count() === 1
            ? ['expenses_minor' => $found['minor'], 'expenses_not_counted' => $found['other']]
            : ['expenses_minor' => 0, 'expenses_not_counted' => $found['count'] + $found['other']];
    }

    public function used(Contract $contract, string $currency): int
    {
        $used = $this->expenses($contract->project_id, $currency)['expenses_minor'];
        foreach ($this->values->byWorkPackage($contract->project_id, $currency) as $package) {
            $used += $package['contracts'][$contract->id]['sales_minor'] ?? 0;
        }

        return $used;
    }
}
