<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Projects\Domain;

use App\Models\ApiToken;
use App\Models\User;
use App\Settings\Settings;
use Brick\Math\BigRational;
use Brick\Math\RoundingMode;
use Modules\Projects\Contracts\ApprovedMinutes;
use Modules\Projects\Contracts\BilledWork;
use Modules\Projects\Contracts\PeopleMinutes;
use Modules\Projects\Contracts\PurchasedCosts;
use Modules\Projects\Contracts\RebilledExpenses;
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
 * The project as a whole (S-1917) is the sum of these rows, never counted anew.
 *
 * @phpstan-type Sees array{sales: bool, cost: bool, invoices: bool}
 * @phpstan-type Part array{sales_minor: int, cost_minor: int, without_sales: int, without_cost: int}
 * @phpstan-type Read array{time: array<string, array{minutes: int, billable_minutes: int, contracts: array<string, array{minutes: int, billable_minutes: int}>}>, values: array<string, array{sales_minor: int, cost_minor: int, without_sales: int, without_cost: int, contracts: array<string, Part>}>, bought: array<string, int>, invoiced: array<string, array{contracts: array<string, int>, left_out: int}>, own: array<string, array{minor: int, counted: int, other: int, missing: int}>, passed_on: array<string, array{count: int, minor: int, other: int}>, percent?: array<string, int>}
 */
final class Figures
{
    /** Figures of a work package added up with its sub-packages (P-5), in this order. */
    private const array ROLLED_UP = ['planned_minutes', 'booked_minutes', 'approved_minutes', 'billable_minutes', 'sales_minor', 'without_sales', 'planned_cost_minor', 'cost_minor', 'without_cost', 'purchased_minor'];

    /** Contracts whose income is agreed, not hours times rate (S-1828): what was invoiced counts. */
    public const array AGREED = ['fixed_price', 'retainer', 'maintenance', 'hour_package'];

    private const array EMPTY = ['planned_cost_minor' => null, 'without_planned_cost' => 0, 'purchased_minor' => 0, 'invoiced_minutes' => 0, 'invoiced_sales_minor' => 0, 'invoiced_without_sales' => 0];

    public function __construct(
        private readonly ApprovedMinutes $minutes,
        private readonly WorkValues $values,
        private readonly BilledWork $billed,
        private readonly PurchasedCosts $purchases,
        private readonly MoneyBudget $money,
        private readonly RebilledExpenses $expenses,
        private readonly Settings $settings,
        private readonly PeopleMinutes $people,
    ) {}

    /** Whether time is charged by the hour: by the contract it stands on, without one by the project. */
    public static function byTheHour(Project $project, ?string $contractType): bool
    {
        return $contractType === null ? in_array($project->billing_model, ['time_and_material', 'mixed'], true) : ! in_array($contractType, self::AGREED, true);
    }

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
     * @return array{packages: array<string, array<string, int|null>>, contracts: array<string, array<string, int|null>>, project: array<string, int|null>}
     */
    public function of(Project $project, iterable $packages, iterable $contracts, User $user): array
    {
        $contracts = array_values([...$contracts]);
        $sees = $this->sees($user, $project->id);
        $read = $this->read([$project->id => $project], [$project->id => $contracts], [$project->id => $sees], null, null);

        return $this->count($project, array_values([...$packages]), $contracts, $sees, $user->can('projects.budget.view', $project), $read, $sees['invoices'] ? $this->billed->byWorkPackage($project->id, $project->currency) : []);
    }

    /**
     * The line of each of several projects (S-2044): the same count as of() for one, with as many questions to the
     * database for many projects as for few of the same currencies. With a period only the time worked, the expenses
     * spent and the invoices issued in it count; a plan and a budget are those of today.
     *
     * @param  list<Project>  $projects  that the user may open
     * @param  string|null  $from  first and last day (Y-m-d), both included; null for all
     * @return array<string, array<string, int|null>> by project; what the user may not see in one is left out there
     */
    public function lines(array $projects, User $user, ?string $from = null, ?string $to = null): array
    {
        return $this->periods($projects, $user, [[$from, $to]])[0];
    }

    /**
     * lines() for several periods, such as the months of a year: projects, plan, contracts and rights are read once.
     *
     * @param  list<Project>  $projects
     * @param  non-empty-list<array{0: string|null, 1: string|null}>  $periods
     * @param  bool  $values  whether anything of value or cost is needed; without it the lines have none
     * @param  bool  $booked  whether the hours booked in a period are needed
     * @return non-empty-list<array<string, array<string, int|null>>> for each period, by project
     */
    public function periods(array $projects, User $user, array $periods, bool $values = true, bool $booked = true): array
    {
        $byId = $sees = $budget = $packages = $contracts = [];
        foreach ($projects as $project) {
            $byId[$project->id] = $project;
            $sees[$project->id] = $values ? $this->sees($user, $project->id) : ['sales' => false, 'cost' => false, 'invoices' => false];
            $budget[$project->id] = $values && $user->can('projects.budget.view', $project);
        }
        foreach (WorkPackage::query()->whereIn('project_id', array_keys($byId))->orderBy('path')->get() as $package) {
            $packages[$package->project_id][] = $package;
        }
        foreach (Contract::query()->whereIn('project_id', array_keys($byId))->orderBy('number')->get() as $contract) {
            $contracts[$contract->project_id][] = $contract;
        }
        // Of today, so the same in every period.
        $percent = array_map(Progress::ofProject(...), $packages);

        return array_map(function (array $period) use ($byId, $contracts, $packages, $sees, $budget, $booked, $percent): array {
            [$from, $to] = $period;
            $read = ['percent' => $percent, ...$this->read($byId, $contracts, $sees, $from, $to)];
            $people = ! $booked || $from === null || $to === null ? null : $this->people->byPerson(array_keys($byId), $from, $to);
            $lines = [];
            foreach ($byId as $id => $project) {
                $line = $this->count($project, $packages[$id] ?? [], $contracts[$id] ?? [], $sees[$id], $budget[$id], $read, null)['project'];
                $lines[$id] = $people === null ? $line : [...$line, 'booked_minutes' => array_sum(array_column($people[$id] ?? [], 'booked'))];
            }

            return $lines;
        }, $periods);
    }

    /**
     * The lines of projects and their work packages as they are, whoever asks: for the light of a project (S-1921), which
     * is the same for everybody. Never shown to a person from here.
     *
     * @param  list<Project>  $projects
     * @return array<string, array{packages: array<string, array<string, int|null>>, project: array<string, int|null>}>
     */
    public function standing(array $projects): array
    {
        $byId = $packages = $contracts = [];
        foreach ($projects as $project) {
            $byId[$project->id] = $project;
        }
        foreach (WorkPackage::query()->whereIn('project_id', array_keys($byId))->orderBy('path')->get() as $package) {
            $packages[$package->project_id][] = $package;
        }
        foreach (Contract::query()->whereIn('project_id', array_keys($byId))->orderBy('number')->get() as $contract) {
            $contracts[$contract->project_id][] = $contract;
        }
        $all = ['sales' => true, 'cost' => true, 'invoices' => true];
        $read = $this->read($byId, $contracts, array_fill_keys(array_keys($byId), $all), null, null);

        return array_map(function (Project $project) use ($packages, $contracts, $all, $read): array {
            ['packages' => $rows, 'project' => $line] = $this->count($project, $packages[$project->id] ?? [], $contracts[$project->id] ?? [], $all, true, $read, null);

            return ['packages' => $rows, 'project' => $line];
        }, $byId);
    }

    /**
     * What the figures of projects are counted from: one question for each currency, never one for each project.
     *
     * @param  array<string, Project>  $projects  by id
     * @param  array<string, list<Contract>>  $contracts  by project
     * @param  array<string, Sees>  $sees  by project
     * @return Read
     */
    private function read(array $projects, array $contracts, array $sees, ?string $from, ?string $to): array
    {
        $read = ['time' => $this->minutes->byWorkPackage(array_keys($projects), $from, $to), 'values' => [], 'bought' => [], 'invoiced' => [], 'own' => [], 'passed_on' => []];
        $start = $this->settings->get('projects.expenses_in_cost_from');
        $asked = [];
        foreach ($projects as $id => $project) {
            $asked[$project->currency] ??= ['valued' => [], 'cost' => [], 'budget' => [], 'agreed' => []];
            if ($sees[$id]['sales'] || $sees[$id]['cost']) {
                $asked[$project->currency]['valued'][] = $id;
            }
            if ($sees[$id]['cost']) {
                $asked[$project->currency]['cost'][] = $id;
            }
            if ($sees[$id]['sales'] && $project->budget_minor !== null) {
                $asked[$project->currency]['budget'][] = $id;
            }
            $numbers = [];
            foreach ($contracts[$id] ?? [] as $contract) {
                $numbers[$contract->id] = $contract->number;
            }
            // Invoices matter where a price is agreed, for who sees value, cost and invoices.
            if ($sees[$id]['sales'] && $sees[$id]['cost'] && $sees[$id]['invoices'] && array_any($contracts[$id] ?? [], fn (Contract $c): bool => in_array($c->contract_type, self::AGREED, true))) {
                $asked[$project->currency]['agreed'][$id] = ['contracts' => $numbers, 'company' => $project->company_id];
            }
        }
        foreach ($asked as $currency => $of) {
            $read['values'] += $of['valued'] === [] ? [] : $this->values->byWorkPackage($of['valued'], $currency, $from, $to);
            $read['bought'] += $of['cost'] === [] ? [] : $this->purchases->byWorkPackage($of['cost'], $currency, $from, $to);
            $read['own'] += $of['cost'] === [] ? [] : $this->expenses->own($of['cost'], $currency, is_string($start) && $start !== '' ? $start : null, $from, $to);
            $read['passed_on'] += $of['budget'] === [] ? [] : $this->expenses->approvedOf($of['budget'], $currency);
            $read['invoiced'] += $of['agreed'] === [] ? [] : $this->billed->invoiced($of['agreed'], $currency, $from, $to);
        }

        return $read;
    }

    /**
     * @param  list<WorkPackage>  $packages  of the project
     * @param  list<Contract>  $contracts  of the project
     * @param  Sees  $sees
     * @param  Read  $read
     * @param  array<string, array{minutes: int, sales_minor: int, without_sales: int, contracts: array<string, array{minutes: int, sales_minor: int, without_sales: int}>}>|null  $billed  null when only the line of the project is asked
     * @return array{packages: array<string, array<string, int|null>>, contracts: array<string, array<string, int|null>>, project: array<string, int|null>}
     */
    private function count(Project $project, array $packages, array $contracts, array $sees, bool $budget, array $read, ?array $billed): array
    {
        $own = [];
        foreach ($packages as $package) {
            $own[$package->id] = true;
        }
        $time = array_intersect_key($read['time'], $own);
        $values = array_intersect_key($read['values'], $own);
        $bought = array_intersect_key($read['bought'], $own);

        $types = [];
        foreach ($contracts as $contract) {
            $types[$contract->id] = $contract->contract_type;
        }
        $margins = $sees['sales'] && $sees['cost'];
        $invoiced = $read['invoiced'][$project->id] ?? null;

        // The line of the project needs only the sums of its packages, not how each stands against its plan.
        $percent = $billed === null ? [] : Progress::of($packages);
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
            if ($billed !== null) {
                $row += self::againstPlan(['planned_minutes' => $package->planned_minutes, ...$row], $percent[$package->id] === 100 || $package->status === 'closed');
            }
            if ($margins && $billed !== null) {
                // An agreed price belongs to the contract as a whole, so its packages have no income of their own.
                // Its time may also be booked on a contract it had before.
                $on = array_unique([$package->contract_id ?? '', ...array_keys($value['contracts'] ?? [])]);
                $timed = array_all($on, fn (string $id): bool => self::byTheHour($project, $id === '' ? null : $types[$id] ?? ''));
                $row += self::margin($timed && $value['without_sales'] === 0 && $value['without_cost'] === 0 ? $value['sales_minor'] : null, $value['cost_minor'] + ($bought[$package->id] ?? 0));
            }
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
        foreach ($billed ?? [] as $package) {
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
            if ($billed !== null && $budget && $sees['sales'] && $contract->budget_minor !== null) {
                $expenses ??= $this->money->expenses($project->id, $project->currency);
                $used = $sales + $expenses['expenses_minor'];
                $money = ['budget_minor' => $contract->budget_minor, 'used_minor' => $used, 'left_minor' => $contract->budget_minor - $used, ...$expenses];
            }
            $margin = [];
            $agreed = in_array($contract->contract_type, self::AGREED, true);
            if ($margins && (! $agreed || $invoiced !== null)) {
                $known = ($sum['without_cost'] ?? 0) === 0 && ($agreed || ($sum['without_sales'] ?? 0) === 0);
                $income = $agreed ? $invoiced['contracts'][$contract->id] ?? 0 : $sales;
                $margin = [
                    'margin_from_invoices' => (int) $agreed,
                    ...($agreed ? ['invoiced_net_minor' => $income, 'invoices_left_out' => $invoiced['left_out']] : []),
                    ...self::margin($known ? $income : null, ($sum['cost_minor'] ?? 0) + $sum['purchased_minor']),
                ];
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
                ...($sees['cost'] ? ['planned_cost_minor' => $sum['planned_cost_minor'], 'without_planned_cost' => $sum['without_planned_cost'], 'cost_minor' => $sum['cost_minor'] ?? 0, 'without_cost' => $sum['without_cost'] ?? 0, 'purchased_minor' => $sum['purchased_minor'], 'cost_total_minor' => ($sum['cost_minor'] ?? 0) + $sum['purchased_minor']] : []),
                ...$margin,
            ];
        }

        return ['packages' => $rows, 'contracts' => $totals, 'project' => $this->whole($project, $packages, $rows, $totals, $types, $sees, $budget, $read)];
    }

    /**
     * The project as a whole (S-1917): its work packages added up, and the income of its contracts, each once. Without
     * the right to see what was invoiced there is no income where a price was agreed: never a part of the sum.
     *
     * @param  list<WorkPackage>  $packages
     * @param  array<string, array<string, int|null>>  $rows  by work package
     * @param  array<string, array<string, int|null>>  $totals  by contract
     * @param  array<string, string>  $types  by contract
     * @param  Sees  $sees
     * @param  Read  $read
     * @return array<string, int|null>
     */
    private function whole(Project $project, array $packages, array $rows, array $totals, array $types, array $sees, bool $budget, array $read): array
    {
        $sum = [];
        foreach ($packages as $package) {
            foreach (['planned_minutes' => $package->planned_minutes, ...$rows[$package->id]] as $key => $value) {
                if (in_array($key, self::ROLLED_UP, true)) {
                    $sum[$key] = $value === null ? $sum[$key] ?? null : ($sum[$key] ?? 0) + $value;
                }
            }
        }
        $line = ['planned_minutes' => $sum['planned_minutes'] ?? null, 'approved_minutes' => $sum['approved_minutes'] ?? 0, 'billable_minutes' => $sum['billable_minutes'] ?? 0, 'percent_complete' => $read['percent'][$project->id] ?? Progress::ofProject($packages)];
        if ($sees['sales']) {
            $line += ['sales_minor' => $sum['sales_minor'] ?? 0, 'without_sales' => $sum['without_sales'] ?? 0];
        }
        if ($sees['cost']) {
            $own = $read['own'][$project->id] ?? ['minor' => 0, 'counted' => 0, 'other' => 0, 'missing' => 0];
            $line += [
                'planned_cost_minor' => $sum['planned_cost_minor'] ?? null, 'without_planned_cost' => count(array_filter($packages, fn (WorkPackage $p): bool => $p->planned_cost_minor === null)),
                'cost_minor' => $sum['cost_minor'] ?? 0, 'without_cost' => $sum['without_cost'] ?? 0, 'purchased_minor' => $sum['purchased_minor'] ?? 0,
                // What employees paid and nobody passes on stands beside the cost, and is part of it from the day the company says.
                'own_expenses_minor' => $own['minor'], 'own_expenses_counted_minor' => $own['counted'], 'own_expenses_other' => $own['other'], 'own_expenses_missing' => $own['missing'],
            ];
        }
        $line = [...$line, ...self::againstPlan($line, $line['percent_complete'] === 100 || $project->status === 'closed')];

        $agreed = array_intersect($types, self::AGREED);
        if ($sees['sales'] && $sees['cost'] && ($agreed === [] || $sees['invoices'])) {
            // By the hour is what is not booked on a contract with an agreed price.
            $hourly = ['approved_minutes' => $line['approved_minutes'], 'sales_minor' => $line['sales_minor'] ?? 0, 'without_sales' => $line['without_sales'] ?? 0];
            $loose = $line['approved_minutes'];
            $income = 0;
            foreach ($totals as $id => $total) {
                $loose -= $total['approved_minutes'] ?? 0;
                if (isset($agreed[$id])) {
                    $income += $total['invoiced_net_minor'] ?? 0;
                    foreach ($hourly as $key => $value) {
                        $hourly[$key] = $value - ($total[$key] ?? 0);
                    }
                }
            }
            // Time on no contract of a project with an agreed price: nobody knows what it brings.
            $unpriced = self::byTheHour($project, null) ? 0 : $loose;
            // An agreed price stands in a contract, and invoices are read by it: without one nobody knows what comes in.
            $lost = $types === [] && ! self::byTheHour($project, null) && $project->billing_model !== 'internal';
            $leftOut = $agreed === [] ? 0 : max(0, ...array_map(fn (array $total): int => $total['invoices_left_out'] ?? 0, array_values($totals)));
            $known = $unpriced === 0 && $hourly['without_sales'] === 0 && $leftOut === 0 && ! $lost;
            $line += [
                'income_minor' => $known ? $income + $hourly['sales_minor'] : null, 'income_without_sales' => $hourly['without_sales'], 'unpriced_minutes' => $unpriced,
                ...($agreed === [] ? [] : ['invoices_left_out' => $leftOut]), ...($lost ? ['without_contract' => 1] : []),
                ...self::margin($known && ($line['without_cost'] ?? 0) === 0 && ($line['own_expenses_missing'] ?? 0) === 0 ? $income + $hourly['sales_minor'] : null, $line['cost_total_minor'] ?? 0),
            ];
        }

        return [...$line, ...($budget && $sees['sales'] ? $this->money->ofProject($project, $line['sales_minor'] ?? 0, $read['passed_on'][$project->id] ?? ['count' => 0, 'minor' => 0, 'other' => 0]) : [])];
    }

    /**
     * How far hours and cost are from the plan (S-1917): only once the work is done or above its plan, before that what
     * is left. Cost is that of the time and of what was bought; with a gap in it its deviation is not known.
     *
     * @param  array<string, int|null>  $row  figures with planned_minutes and approved_minutes, and those of the cost where they may be seen
     * @return array<string, int|null>
     */
    private static function againstPlan(array $row, bool $done): array
    {
        $away = fn (?int $planned, int $actual): ?int => $planned !== null && ($done || $actual > $planned) ? $actual - $planned : null;
        $percent = fn (?int $planned, ?int $away): ?int => $away === null || $planned === null || $planned === 0 ? null : BigRational::of($away)->multipliedBy(100)->dividedBy($planned)->toScale(0, RoundingMode::HalfUp)->toInt();
        [$planned, $approved] = [$row['planned_minutes'] ?? null, $row['approved_minutes'] ?? 0];
        $hours = $away($planned, $approved);
        $result = ['deviation_minutes' => $hours, 'deviation_percent' => $percent($planned, $hours), 'left_minutes' => $planned === null || $hours !== null ? null : $planned - $approved];
        if (! array_key_exists('cost_minor', $row)) {
            return $result;
        }
        $total = ($row['cost_minor'] ?? 0) + ($row['purchased_minor'] ?? 0) + ($row['own_expenses_counted_minor'] ?? 0);
        $cost = ($row['without_cost'] ?? 0) === 0 && ($row['own_expenses_missing'] ?? 0) === 0 ? $away($row['planned_cost_minor'] ?? null, $total) : null;

        return [...$result, 'cost_total_minor' => $total, 'deviation_cost_minor' => $cost, 'deviation_cost_percent' => $percent($row['planned_cost_minor'] ?? null, $cost)];
    }

    /**
     * What is left of an income after its cost (S-1828), and its share of the income in whole percent.
     *
     * @param  int|null  $income  null where a part of it, or of the cost, is not known: a sum with gaps is no margin
     * @return array{margin_minor: int|null, margin_percent: int|null}
     */
    private static function margin(?int $income, int $cost): array
    {
        return [
            'margin_minor' => $income === null ? null : $income - $cost,
            'margin_percent' => $income === null || $income <= 0 ? null : BigRational::of($income - $cost)->multipliedBy(100)->dividedBy($income)->toScale(0, RoundingMode::HalfUp)->toInt(),
        ];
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
            $sum += self::againstPlan($sum, ($rows[$id]['percent_complete'] ?? null) === 100);
            // With one package whose margin is not known there is none for all of them.
            if (array_key_exists('margin_minor', $rows[$id])) {
                $all = array_all($list, fn (array $row): bool => is_int($row['margin_minor'] ?? null));
                $sum += self::margin($all ? $sum['sales_minor'] ?? 0 : null, ($sum['cost_minor'] ?? 0) + ($sum['purchased_minor'] ?? 0));
            }
            $result[$id] = $sum;
        }

        return $result;
    }
}
