<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Projects\Domain;

use App\Models\ApiToken;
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
    private const array EMPTY = ['planned_cost_minor' => null, 'without_planned_cost' => 0, 'invoiced_minutes' => 0, 'invoiced_sales_minor' => 0, 'invoiced_without_sales' => 0];

    public function __construct(
        private readonly ApprovedMinutes $minutes,
        private readonly WorkValues $values,
        private readonly BilledWork $billed,
    ) {}

    /**
     * What the user may see. An API token narrows it further: values and cost
     * need rates:read, invoiced figures invoices:read (SEC-26); a session is
     * not narrowed.
     *
     * @return Sees
     */
    public function sees(User $user, string $projectId): array
    {
        $sees = [...$this->values->sees($user, $projectId), 'invoices' => $this->billed->seenBy($user, $projectId)];
        if (! $user->currentAccessToken() instanceof ApiToken) {
            return $sees;
        }
        $rates = $user->tokenCan('rates:read');

        return ['sales' => $sees['sales'] && $rates, 'cost' => $sees['cost'] && $rates, 'invoices' => $sees['invoices'] && $user->tokenCan('invoices:read')];
    }

    /** Whether the user may set a planned cost: who may see cost, over the API with rates:write (SEC-26). */
    public function setsCost(User $user, string $projectId): bool
    {
        return $this->values->sees($user, $projectId)['cost']
            && (! $user->currentAccessToken() instanceof ApiToken || $user->tokenCan('rates:write'));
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
            $sum = $sums[$package->contract_id] ?? self::EMPTY;
            foreach (['approved_minutes', 'billable_minutes', 'sales_minor', 'without_sales', 'cost_minor', 'without_cost'] as $key) {
                if (isset($row[$key])) {
                    $sum[$key] = ($sum[$key] ?? 0) + $row[$key];
                }
            }
            if ($package->planned_cost_minor !== null) {
                $sum['planned_cost_minor'] = ($sum['planned_cost_minor'] ?? 0) + $package->planned_cost_minor;
            } else {
                // The planned cost of a contract leaves these out (FIN-11).
                $sum['without_planned_cost']++;
            }
            $sum['invoiced_minutes'] += $billed[$package->id]['minutes'] ?? 0;
            $sum['invoiced_sales_minor'] += $billed[$package->id]['sales_minor'] ?? 0;
            $sum['invoiced_without_sales'] += $billed[$package->id]['without_sales'] ?? 0;
            $sums[$package->contract_id] = $sum;
        }

        $totals = [];
        foreach ($contracts as $contract) {
            $sum = $sums[$contract->id] ?? self::EMPTY;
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
                ...($sees['sales'] && $sees['invoices'] ? ['invoiced_sales_minor' => $sum['invoiced_sales_minor'], 'not_invoiced_sales_minor' => $sales - $sum['invoiced_sales_minor'], 'invoiced_without_sales' => $sum['invoiced_without_sales']] : []),
                ...($sees['cost'] ? ['planned_cost_minor' => $sum['planned_cost_minor'], 'without_planned_cost' => $sum['without_planned_cost'], 'cost_minor' => $sum['cost_minor'] ?? 0, 'without_cost' => $sum['without_cost'] ?? 0] : []),
            ];
        }

        return ['packages' => $rows, 'contracts' => $totals];
    }
}
