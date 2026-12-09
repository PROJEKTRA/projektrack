<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Projects\Domain;

use App\Models\User;
use Modules\Projects\Contracts\ApprovedMinutes;
use Modules\Projects\Contracts\BilledWork;
use Modules\Projects\Contracts\WorkValues;

/**
 * Plan against actual per work package (S-0942) and totals per contract
 * (S-0944, S-0945): approved time, billable time, sales value, cost and what
 * was invoiced. Every sum comes from the database; money in minor units of the
 * currency of the project, time in whole minutes. Values only for those who
 * may see them; a figure the user may not see is left out, never blanked.
 *
 * @phpstan-type Sees array{sales: bool, cost: bool, invoices: bool}
 */
final class Figures
{
    public function __construct(
        private readonly ApprovedMinutes $minutes,
        private readonly WorkValues $values,
        private readonly BilledWork $billed,
    ) {}

    /** @return Sees */
    public function sees(User $user, string $projectId): array
    {
        return [...$this->values->sees($user, $projectId), 'invoices' => $this->billed->seenBy($user, $projectId)];
    }

    /**
     * @param  iterable<WorkPackage>  $packages  of the project
     * @param  iterable<Contract>  $contracts  of the project
     * @return array{packages: array<string, array<string, int|null>>, contracts: array<string, array<string, int|null>>}
     */
    public function of(Project $project, iterable $packages, iterable $contracts, User $user): array
    {
        $sees = $this->sees($user, $project->id);
        $time = $this->minutes->byWorkPackage($project->id);
        $values = $sees['sales'] || $sees['cost'] ? $this->values->byWorkPackage($project->id, $project->currency) : [];
        $billed = $sees['invoices'] ? $this->billed->byWorkPackage($project->id, $project->currency) : [];

        $rows = [];
        $sums = [];
        foreach ($packages as $package) {
            $value = $values[$package->id] ?? ['sales_minor' => 0, 'cost_minor' => 0, 'without_sales' => 0, 'without_cost' => 0];
            $row = [
                'approved_minutes' => $time[$package->id]['minutes'] ?? 0,
                'billable_minutes' => $time[$package->id]['billable_minutes'] ?? 0,
                ...($sees['sales'] ? ['sales_minor' => $value['sales_minor'], 'without_sales' => $value['without_sales']] : []),
                ...($sees['cost'] ? ['planned_cost_minor' => $package->planned_cost_minor, 'cost_minor' => $value['cost_minor'], 'without_cost' => $value['without_cost']] : []),
            ];
            $rows[$package->id] = $row;
            if ($package->contract_id === null) {
                continue;
            }
            $sum = $sums[$package->contract_id] ?? ['planned_cost_minor' => null, 'invoiced_minutes' => 0, 'invoiced_sales_minor' => 0];
            foreach (['approved_minutes', 'billable_minutes', 'sales_minor', 'without_sales', 'cost_minor', 'without_cost'] as $key) {
                if (isset($row[$key])) {
                    $sum[$key] = ($sum[$key] ?? 0) + $row[$key];
                }
            }
            if ($package->planned_cost_minor !== null) {
                $sum['planned_cost_minor'] = ($sum['planned_cost_minor'] ?? 0) + $package->planned_cost_minor;
            }
            $sum['invoiced_minutes'] += $billed[$package->id]['minutes'] ?? 0;
            $sum['invoiced_sales_minor'] += $billed[$package->id]['sales_minor'] ?? 0;
            $sums[$package->contract_id] = $sum;
        }

        $totals = [];
        foreach ($contracts as $contract) {
            $sum = $sums[$contract->id] ?? ['planned_cost_minor' => null, 'invoiced_minutes' => 0, 'invoiced_sales_minor' => 0];
            $approved = $sum['approved_minutes'] ?? 0;
            $billable = $sum['billable_minutes'] ?? 0;
            $sales = $sum['sales_minor'] ?? 0;
            // The budget is an effort budget: approved working time before rounding (ADR-0010).
            $totals[$contract->id] = [
                'approved_minutes' => $approved,
                'billable_minutes' => $billable,
                'budget_minutes' => $contract->budget_minutes,
                'remaining_minutes' => $contract->budget_minutes === null ? null : $contract->budget_minutes - $approved,
                ...($sees['invoices'] ? ['invoiced_minutes' => $sum['invoiced_minutes'], 'not_invoiced_minutes' => $billable - $sum['invoiced_minutes']] : []),
                ...($sees['sales'] ? ['sales_minor' => $sales, 'without_sales' => $sum['without_sales'] ?? 0] : []),
                ...($sees['sales'] && $sees['invoices'] ? ['invoiced_sales_minor' => $sum['invoiced_sales_minor'], 'not_invoiced_sales_minor' => $sales - $sum['invoiced_sales_minor']] : []),
                ...($sees['cost'] ? ['planned_cost_minor' => $sum['planned_cost_minor'], 'cost_minor' => $sum['cost_minor'] ?? 0, 'without_cost' => $sum['without_cost'] ?? 0] : []),
            ];
        }

        return ['packages' => $rows, 'contracts' => $totals];
    }
}
