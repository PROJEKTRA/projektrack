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
use Modules\Projects\Contracts\PurchasedCosts;
use Modules\Projects\Contracts\WorkValues;

/**
 * Plan against actual per work package (S-0942) and totals per contract
 * (S-0944, S-0945): approved time, billable time, sales value, cost and what
 * was invoiced. Time counts at the contract its work package had when it was
 * booked; the planned cost at the contract the package has now (P-4). Every
 * sum comes from the database; money in minor units of the currency of the
 * project, time in whole minutes. What was bought (PRD-INV-14) belongs to a work
 * package, so it counts at the contract the package has now. Values only for those who may see them; a
 * figure the user may not see is left out, never blanked.
 *
 * @phpstan-type Sees array{sales: bool, cost: bool, invoices: bool}
 */
final class Figures
{
    /** Figures of a work package added up with its sub-packages (P-5), in this order. */
    private const array ROLLED_UP = ['planned_minutes', 'booked_minutes', 'approved_minutes', 'billable_minutes', 'sales_minor', 'without_sales', 'planned_cost_minor', 'cost_minor', 'without_cost', 'purchased_minor'];

    private const array EMPTY = ['planned_cost_minor' => null, 'without_planned_cost' => 0, 'purchased_minor' => 0, 'invoiced_minutes' => 0, 'invoiced_sales_minor' => 0, 'invoiced_without_sales' => 0];

    public function __construct(
        private readonly ApprovedMinutes $minutes,
        private readonly WorkValues $values,
        private readonly BilledWork $billed,
        private readonly PurchasedCosts $purchases,
        private readonly MoneyBudget $money,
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
        $budget = $user->can('projects.budget.view', $project);
        $time = $this->minutes->byWorkPackage($project->id);
        $values = $sees['sales'] || $sees['cost'] ? $this->values->byWorkPackage($project->id, $project->currency) : [];
        $billed = $sees['invoices'] ? $this->billed->byWorkPackage($project->id, $project->currency) : [];

        $bought = $sees['cost'] ? $this->purchases->byWorkPackage($project->id, $project->currency) : [];

        $rows = [];
        $sums = [];
        foreach ($packages as $package) {
            $value = $values[$package->id] ?? ['sales_minor' => 0, 'cost_minor' => 0, 'without_sales' => 0, 'without_cost' => 0];
            $row = [
                'approved_minutes' => $time[$package->id]['minutes'] ?? 0,
                'billable_minutes' => $time[$package->id]['billable_minutes'] ?? 0,
                ...($sees['sales'] ? ['sales_minor' => $value['sales_minor'], 'without_sales' => $value['without_sales']] : []),
                ...($sees['cost'] ? ['planned_cost_minor' => $package->planned_cost_minor, 'cost_minor' => $value['cost_minor'], 'without_cost' => $value['without_cost'], 'purchased_minor' => $bought[$package->id] ?? 0] : []),
            ];
            $rows[$package->id] = $row;
            if ($package->contract_id === null) {
                continue;
            }
            // The plan belongs to the package: it counts at the contract the package has now.
            $sum = $sums[$package->contract_id] ?? self::EMPTY;
            $sum['purchased_minor'] += $bought[$package->id] ?? 0;
            if ($package->planned_cost_minor !== null) {
                $sum['planned_cost_minor'] = ($sum['planned_cost_minor'] ?? 0) + $package->planned_cost_minor;
            } else {
                // The planned cost of a contract leaves these out (FIN-11).
                $sum['without_planned_cost']++;
            }
            $sums[$package->contract_id] = $sum;
        }

        // Time, its values and what was invoiced count at the contract the time was booked on, wherever its package is now (P-4).
        $parts = [];
        foreach ($time as $package) {
            foreach ($package['contracts'] as $contract => $part) {
                $parts[$contract][] = ['approved_minutes' => $part['minutes'], 'billable_minutes' => $part['billable_minutes']];
            }
        }
        foreach ($values as $package) {
            foreach ($package['contracts'] as $contract => $part) {
                $parts[$contract][] = [
                    ...($sees['sales'] ? ['sales_minor' => $part['sales_minor'], 'without_sales' => $part['without_sales']] : []),
                    ...($sees['cost'] ? ['cost_minor' => $part['cost_minor'], 'without_cost' => $part['without_cost']] : []),
                ];
            }
        }
        foreach ($billed as $package) {
            foreach ($package['contracts'] as $contract => $part) {
                $parts[$contract][] = ['invoiced_minutes' => $part['minutes'], 'invoiced_sales_minor' => $part['sales_minor'], 'invoiced_without_sales' => $part['without_sales']];
            }
        }
        foreach ($parts as $contract => $list) {
            $sum = $sums[$contract] ?? self::EMPTY;
            foreach ($list as $part) {
                foreach ($part as $key => $value) {
                    $sum[$key] = ($sum[$key] ?? 0) + $value;
                }
            }
            $sums[$contract] = $sum;
        }

        $totals = [];
        $expenses = null;
        foreach ($contracts as $contract) {
            $sum = $sums[$contract->id] ?? self::EMPTY;
            $approved = $sum['approved_minutes'] ?? 0;
            $billable = $sum['billable_minutes'] ?? 0;
            $sales = $sum['sales_minor'] ?? 0;
            $money = [];
            if ($budget && $sees['sales'] && $contract->budget_minor !== null) {
                $expenses ??= $this->money->expenses($project->id, $project->currency);
                $used = $sales + $expenses['expenses_minor'];
                $money = ['budget_minor' => $contract->budget_minor, 'used_minor' => $used, 'left_minor' => $contract->budget_minor - $used, ...$expenses];
            }
            // The budget is an effort budget: approved working time before rounding (ADR-0010).
            $totals[$contract->id] = [
                'approved_minutes' => $approved,
                'billable_minutes' => $billable,
                // The hour budget only for those who may see the budget of the project (BL-124).
                ...($budget ? ['budget_minutes' => $contract->budget_minutes, 'remaining_minutes' => $contract->budget_minutes === null ? null : $contract->budget_minutes - $approved] : []),
                ...$money,
                ...($sees['invoices'] ? ['invoiced_minutes' => $sum['invoiced_minutes'], 'not_invoiced_minutes' => $billable - $sum['invoiced_minutes']] : []),
                ...($sees['sales'] ? ['sales_minor' => $sales, 'without_sales' => $sum['without_sales'] ?? 0] : []),
                ...($sees['sales'] && $sees['invoices'] ? ['invoiced_sales_minor' => $sum['invoiced_sales_minor'], 'not_invoiced_sales_minor' => $sales - $sum['invoiced_sales_minor'], 'invoiced_without_sales' => $sum['invoiced_without_sales']] : []),
                ...($sees['cost'] ? ['planned_cost_minor' => $sum['planned_cost_minor'], 'without_planned_cost' => $sum['without_planned_cost'], 'cost_minor' => $sum['cost_minor'] ?? 0, 'without_cost' => $sum['without_cost'] ?? 0, 'purchased_minor' => $sum['purchased_minor']] : []),
            ];
        }

        return ['packages' => $rows, 'contracts' => $totals];
    }

    /**
     * The figures of each work package that has sub-packages, its own and those
     * of every package below it together (P-5). Added up from the rows, whose
     * sums the database took, so no query per package; values stay as rounded
     * per package and rate, as invoice lines from time are. A figure the rows
     * leave out is left out here too.
     *
     * @param  array<string, string|null>  $parents  work package id => id of its parent
     * @param  array<string, array<string, mixed>>  $rows  work package id => its own figures: planned_minutes, booked_minutes and those of of()
     * @return array<string, array<string, int|null>> work package id => sums, only packages with sub-packages
     */
    public static function includingChildren(array $parents, array $rows): array
    {
        $below = [];
        foreach (array_keys($rows) as $id) {
            $seen = [];
            for ($at = $parents[$id] ?? null; $at !== null && isset($rows[$at]) && ! isset($seen[$at]); $at = $parents[$at] ?? null) {
                $seen[$at] = true;
                $below[$at][] = $id;
            }
        }

        $result = [];
        foreach ($below as $id => $ids) {
            $list = array_map(fn (string $one): array => $rows[$one], [$id, ...$ids]);
            $sum = [];
            foreach (self::ROLLED_UP as $key) {
                if (! array_key_exists($key, $rows[$id])) {
                    continue;
                }
                $known = array_filter(array_map(fn (array $row): mixed => $row[$key] ?? null, $list), is_int(...));
                // A plan is null where no package has one, as for a single package.
                $sum[$key] = in_array($key, ['planned_minutes', 'planned_cost_minor'], true) && $known === [] ? null : array_sum($known);
                if ($key === 'planned_cost_minor') {
                    // Packages without a planned cost are left out of it, and counted (FIN-11).
                    $sum['without_planned_cost'] = count($list) - count($known);
                }
            }
            $result[$id] = $sum;
        }

        return $result;
    }
}
