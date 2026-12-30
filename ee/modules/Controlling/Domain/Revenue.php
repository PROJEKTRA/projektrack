<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\Controlling\Domain;

use App\Domain\Money\Amount;
use App\Models\ApiToken;
use App\Models\User;
use Carbon\CarbonImmutable;
use Closure;
use Modules\Crm\Contracts\CompanyDirectory;
use Modules\Invoices\Contracts\IssuedIncome;
use Modules\Projects\Contracts\BilledWork;
use Modules\Projects\Domain\Contract;
use Modules\Projects\Domain\Figures;
use Modules\Projects\Domain\Project;
use Modules\Projects\Domain\Projects;
use Modules\Projects\Domain\WorkPackage;
use Modules\Rates\Contracts\CurrencySums;
use Modules\Rates\Contracts\ExpectedRates;
use Modules\Timesheets\Contracts\SubmittedTime;

/**
 * What was invoiced, what is approved and on no issued invoice, and about how much is handed in and not approved yet
 * (S-1920). An agreed price brings what is invoiced; its hours are named without a value. Every value is rounded once
 * for each month, work package, contract and rate, so the sums are the same by customer, project and month.
 *
 * @phpstan-type Work array{open_minor: int, open_minutes: int, draft_minutes: int, without_rate_minutes: int, agreed_minutes: int, submitted_minor: int, submitted_minutes: int, submitted_without_rate_minutes: int, submitted_agreed_minutes: int}
 * @phpstan-type Cell array{currency: string, invoiced_minor: int, expenses_minor: int, open_minor: int, open_minutes: int, draft_minutes: int, without_rate_minutes: int, agreed_minutes: int, submitted_minor: int, submitted_minutes: int, submitted_without_rate_minutes: int, submitted_agreed_minutes: int}
 * @phpstan-type Total array{currency: string, invoiced_minor: int|null, expenses_minor: int|null, open_minor: int|null, submitted_minor: int|null, converted: bool, missing: list<string>, rates: list<array{currency: string, rate: string, date: string|null}>}
 */
final readonly class Revenue
{
    /** Months one question may span. */
    public const int MONTHS = 24;

    public const array BY = ['customer', 'project', 'month'];

    private const array WORK = ['open_minor' => 0, 'open_minutes' => 0, 'draft_minutes' => 0, 'without_rate_minutes' => 0, 'agreed_minutes' => 0, 'submitted_minor' => 0, 'submitted_minutes' => 0, 'submitted_without_rate_minutes' => 0, 'submitted_agreed_minutes' => 0];

    private const array CELL = ['invoiced_minor' => 0, 'expenses_minor' => 0, ...self::WORK];

    public function __construct(
        private Projects $projects,
        private Figures $figures,
        private IssuedIncome $income,
        private BilledWork $billed,
        private SubmittedTime $submitted,
        private ExpectedRates $rates,
        private CurrencySums $currencies,
        private CompanyDirectory $companies,
    ) {}

    /** Whether the person sees the revenue of the whole company, also of invoices for no project. */
    public function whole(User $user): bool
    {
        return $user->can('projects.view') && $user->can('controlling.view') && $user->can('invoices.view') && $user->can('rates.view_sales') && $this->token($user);
    }

    /** @return array<string, Project> the projects whose revenue the person may see, by id */
    public function visible(User $user): array
    {
        $projects = $this->projects->visibleTo($user)->orderBy('name')->orderBy('id')->get()->all();
        if (! $this->whole($user)) {
            $projects = array_filter($projects, function (Project $project) use ($user): bool {
                $sees = $this->figures->sees($user, $project->id);

                return $sees['sales'] && $sees['invoices'] && $user->can('controlling.view', $project);
            });
        }

        $byId = [];
        foreach ($projects as $project) {
            $byId[$project->id] = $project;
        }

        return $byId;
    }

    /**
     * @param  string  $from  first and last month (Y-m)
     * @param  'customer'|'project'|'month'  $by
     * @param  array<string, Project>  $projects  of visible()
     * @param  bool  $whole  of whole()
     * @param  string|null  $customer  only this customer
     * @param  string|null  $only  only this project, then with its work packages
     * @return array{from: string, to: string, by: string, whole: bool, rows: list<array<string, mixed>>, sums: list<Cell>, total: Total, earlier_minutes: int, packages?: list<array<string, mixed>>}
     */
    public function of(array $projects, bool $whole, string $from, string $to, string $by, ?string $customer = null, ?string $only = null): array
    {
        $shown = $projects = array_filter($projects, fn (Project $p): bool => $only === null || $p->id === $only);
        // Hours belong to the customer the project has today, a document to the one it was written for.
        $projects = array_filter($projects, fn (Project $p): bool => $customer === null || $p->company_id === $customer);
        $first = $this->month($from);
        $months = [$from];
        for ($at = $first->addMonth(); $at->format('Y-m') <= $to; $at = $at->addMonth()) {
            $months[] = $at->format('Y-m');
        }
        $last = $this->month($to)->endOfMonth()->toDateString();

        $cells = $sums = $packages = [];
        foreach ($this->invoiced($shown, $whole && $only === null, $first->toDateString(), $last, $customer) as [$month, $company, $project, $currency, $values]) {
            $row = ['customer' => $company, 'project' => $project ?? '', 'month' => $month][$by];
            $cells[$row][$currency] = $this->plus($cells[$row][$currency] ?? null, $currency, $values);
            $sums[$currency] = $this->plus($sums[$currency] ?? null, $currency, $values);
        }
        foreach ($projects === [] ? [] : $this->work($projects, $months, $last) as [$month, $project, $package, $values]) {
            $row = ['customer' => $project->company_id, 'project' => $project->id, 'month' => $month][$by];
            $cells[$row][$project->currency] = $this->plus($cells[$row][$project->currency] ?? null, $project->currency, $values);
            $sums[$project->currency] = $this->plus($sums[$project->currency] ?? null, $project->currency, $values);
            foreach ($values as $key => $value) {
                $packages[$package][$key] = ($packages[$package][$key] ?? 0) + $value;
            }
        }

        ksort($sums);

        return [
            'from' => $from, 'to' => $to, 'by' => $by, 'whole' => $whole, 'rows' => $this->rows($cells, $by, $shown, $months, array_keys($sums)), 'sums' => array_values($sums), 'total' => $this->total(array_values($sums), $last),
            'earlier_minutes' => $this->earlier($projects, $first->toDateString()),
            ...($only === null ? [] : ['packages' => $this->packages($packages, $shown[$only]->currency ?? '')]),
        ];
    }

    /**
     * @param  array<string, Project>  $projects
     * @param  bool  $whole  also what belongs to no project
     * @return list<array{0: string, 1: string, 2: string|null, 3: string, 4: array{invoiced_minor: int, expenses_minor: int}}> month, customer, project, currency and values
     */
    private function invoiced(array $projects, bool $whole, string $from, string $to, ?string $customer): array
    {
        // An invoice without a project names its contract: a monthly one by itself, one written by hand by the number.
        $ofContract = $ofNumber = [];
        $found = $this->income->sums($from, $to);
        // The contract itself is certain, whoever its project belongs to today; a number is one of the customer.
        foreach (Contract::query()->whereIn('id', array_values(array_unique(array_filter(array_column($found, 'contract_id')))))->get(['id', 'tenant_id', 'project_id']) as $contract) {
            $ofContract[$contract->id] = $contract->project_id;
        }
        $companies = array_values(array_unique(array_column($found, 'company_id')));
        $of = Project::query()->whereIn('company_id', $companies)->pluck('company_id', 'id')->all();
        foreach ($of === [] ? [] : Contract::query()->whereIn('project_id', array_keys($of))->get(['id', 'tenant_id', 'project_id', 'number']) as $contract) {
            $ofNumber[(is_string($of[$contract->project_id] ?? null) ? $of[$contract->project_id] : '').'|'.$contract->number][] = $contract->project_id;
        }
        $result = [];
        foreach ($found as $row) {
            $named = $row['contract_number'] === null ? [] : array_values(array_unique($ofNumber[$row['company_id'].'|'.$row['contract_number']] ?? []));
            $project = $row['project_id'] ?? $ofContract[$row['contract_id'] ?? ''] ?? (count($named) === 1 ? $named[0] : null);
            if (($customer !== null && $row['company_id'] !== $customer) || ! ($project === null ? $whole : isset($projects[$project]))) {
                continue;
            }
            $result[] = [$row['month'], $row['company_id'], $project, $row['currency'], ['invoiced_minor' => $row['net_minor'] - $row['expenses_minor'], 'expenses_minor' => $row['expenses_minor']]];
        }

        return $result;
    }

    /**
     * Hours on no issued invoice and those handed in.
     *
     * @param  non-empty-array<string, Project>  $projects
     * @param  non-empty-list<string>  $months
     * @return list<array{0: string, 1: Project, 2: string, 3: array<string, int>}> month, project, work package and values
     */
    private function work(array $projects, array $months, string $last): array
    {
        $places = WorkPackage::query()->whereIn('project_id', array_keys($projects))->pluck('project_id', 'id')->all();
        $kind = $this->kinds($projects);
        $currencies = [];
        foreach ($projects as $id => $project) {
            $currencies[$project->currency][] = $id;
        }
        $result = [];
        foreach ($currencies as $currency => $ids) {
            foreach ($this->billed->notInvoiced($ids, $currency, $months) as $row) {
                $project = $projects[is_string($places[$row['work_package_id']] ?? null) ? $places[$row['work_package_id']] : ''] ?? null;
                $how = $project === null ? 'internal' : $kind($project, $row['contract_id']);
                if ($project !== null && $how !== 'internal') {
                    $result[] = [$row['month'], $project, $row['work_package_id'], $how === 'agreed' ? ['agreed_minutes' => $row['minutes']] : ['open_minor' => $row['sales_minor'], 'open_minutes' => $row['minutes'], 'draft_minutes' => $row['draft_minutes'], 'without_rate_minutes' => $row['without_rate_minutes']]];
                }
            }
        }

        $entries = [];
        foreach ($this->submitted->billable(array_keys($projects), $this->month($months[0])->toDateString(), $last) as $entry) {
            $how = $kind($projects[$entry['project_id']], $entry['contract_id']);
            if ($how === 'agreed') {
                $result[] = [substr($entry['date'], 0, 7), $projects[$entry['project_id']], $entry['work_package_id'], ['submitted_agreed_minutes' => $entry['billable_minutes']]];
            } elseif ($how === 'hour') {
                $entries[] = $entry;
            }
        }
        $rates = $this->rates->expected($entries);
        $minutes = [];
        foreach ($entries as $i => $entry) {
            $key = implode('|', [substr($entry['date'], 0, 7), $entry['project_id'], $entry['work_package_id'], $entry['contract_id'], $rates[$i]]);
            $minutes[$key] = [substr($entry['date'], 0, 7), $entry['project_id'], $entry['work_package_id'], $rates[$i], ($minutes[$key][4] ?? 0) + $entry['billable_minutes']];
        }
        foreach ($minutes as [$month, $project, $package, $rate, $sum]) {
            $result[] = [$month, $projects[$project], $package, ['submitted_minor' => $rate === null ? 0 : Amount::time($sum, $rate, $projects[$project]->currency), 'submitted_minutes' => $sum, 'submitted_without_rate_minutes' => $rate === null ? $sum : 0]];
        }

        return $result;
    }

    /**
     * How an hour of a project is paid, on a contract or on none.
     *
     * @param  non-empty-array<string, Project>  $projects
     * @return Closure(Project, string|null): ('hour'|'agreed'|'internal')
     */
    private function kinds(array $projects): Closure
    {
        $types = Contract::query()->whereIn('project_id', array_keys($projects))->pluck('contract_type', 'id')->all();

        return function (Project $project, ?string $contract) use ($types): string {
            $type = $contract === null ? null : $types[$contract] ?? null;

            return Figures::byTheHour($project, is_string($type) ? $type : null) ? 'hour' : ($contract === null && $project->billing_model === 'internal' ? 'internal' : 'agreed');
        };
    }

    /**
     * Approved hours by the hour from before the period that wait for an invoice, so that none is forgotten.
     *
     * @param  array<string, Project>  $projects
     */
    private function earlier(array $projects, string $day): int
    {
        if ($projects === []) {
            return 0;
        }
        $places = WorkPackage::query()->whereIn('project_id', array_keys($projects))->pluck('project_id', 'id')->all();
        $kind = $this->kinds($projects);
        $minutes = 0;
        foreach ($this->billed->notInvoicedBefore(array_keys($projects), $day) as $row) {
            $project = $projects[is_string($places[$row['work_package_id']] ?? null) ? $places[$row['work_package_id']] : ''] ?? null;
            $minutes += $project !== null && $kind($project, $row['contract_id']) === 'hour' ? $row['minutes'] : 0;
        }

        return $minutes;
    }

    /**
     * @param  array<string, array<string, Cell>>  $cells
     * @param  array<string, Project>  $projects
     * @param  list<string>  $months
     * @param  list<string>  $currencies
     * @return list<array<string, mixed>>
     */
    private function rows(array $cells, string $by, array $projects, array $months, array $currencies): array
    {
        $rows = [];
        if ($by === 'month') {
            // Every month of the period, also one with nothing in it.
            foreach ($months as $month) {
                foreach ($currencies as $currency) {
                    $rows[] = ['id' => $month, 'name' => null, ...($cells[$month][$currency] ?? ['currency' => $currency, ...self::CELL])];
                }
            }

            return $rows;
        }
        $names = $by === 'project' ? array_map(fn (Project $p): string => $p->name, $projects) : $this->companies->names(array_map(strval(...), array_keys($cells)));
        foreach ($cells as $id => $of) {
            foreach ($of as $cell) {
                $rows[] = ['id' => $id === '' ? null : $id, 'name' => $names[$id] ?? null, ...$cell];
            }
        }
        // By name, and what belongs to no project at the end.
        usort($rows, fn (array $a, array $b): int => [$a['id'] === null, mb_strtolower($a['name'] ?? ''), $a['id'], $a['currency']] <=> [$b['id'] === null, mb_strtolower($b['name'] ?? ''), $b['id'], $b['currency']]);

        return $rows;
    }

    /**
     * @param  array<string, array<string, int>>  $values  by work package
     * @return list<array<string, mixed>>
     */
    private function packages(array $values, string $currency): array
    {
        $rows = [];
        foreach (WorkPackage::query()->whereIn('id', array_keys($values))->orderBy('path')->get() as $package) {
            $rows[] = ['id' => $package->id, 'name' => $package->name, 'currency' => $currency, ...self::WORK, ...$values[$package->id] ?? []];
        }

        return $rows;
    }

    /**
     * @param  list<Cell>  $sums
     * @return Total
     */
    private function total(array $sums, string $last): array
    {
        $day = $this->currencies->day($last);
        $total = $rates = [];
        $all = null;
        foreach (['invoiced_minor', 'expenses_minor', 'open_minor', 'submitted_minor'] as $key) {
            // A currency with nothing in it needs no rate.
            $all = $this->currencies->of(array_values(array_map(fn (array $sum): array => ['currency' => $sum['currency'], 'minor' => $sum[$key]], array_filter($sums, fn (array $sum): bool => $sum[$key] !== 0))), $day);
            $total[$key] = $all['total_minor'];
            $total['converted'] = ($total['converted'] ?? false) || $all['converted'];
            $total['missing'] = array_values(array_unique([...$total['missing'] ?? [], ...$all['missing']]));
            foreach ($all['sums'] as $sum) {
                if ($sum['rate'] !== null) {
                    $rates[$sum['currency']] = ['currency' => $sum['currency'], 'rate' => $sum['rate'], 'date' => $sum['rate_date']];
                }
            }
        }

        return ['currency' => $all['base'], ...$total, 'rates' => array_values($rates)];
    }

    /**
     * @param  Cell|null  $cell
     * @param  array<string, int>  $values
     * @return Cell
     */
    private function plus(?array $cell, string $currency, array $values): array
    {
        $cell ??= ['currency' => $currency, ...self::CELL];
        foreach (array_keys(self::CELL) as $key) {
            $cell[$key] += $values[$key] ?? 0;
        }

        return $cell;
    }

    private function month(string $month): CarbonImmutable
    {
        return CarbonImmutable::parse(substr($month, 0, 7).'-01', 'UTC');
    }

    /** Values need rates:read, invoices invoices:read; a session is not narrowed (SEC-26). */
    private function token(User $user): bool
    {
        return ! $user->currentAccessToken() instanceof ApiToken || ($user->tokenCan('rates:read') && $user->tokenCan('invoices:read'));
    }
}
