<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\Controlling\Domain;

use App\Domain\Money\Amount;
use Carbon\CarbonImmutable;
use Modules\Invoices\Contracts\ComingInvoices;
use Modules\Projects\Contracts\ApprovedMinutes;
use Modules\Projects\Contracts\BilledWork;
use Modules\Projects\Domain\Contract;
use Modules\Projects\Domain\Figures;
use Modules\Projects\Domain\Project;
use Modules\Projects\Domain\WorkPackage;
use Modules\Rates\Contracts\CurrencySums;
use Modules\Rates\Contracts\ExpectedRates;
use Modules\Timesheets\Contracts\CompanyDays;

/**
 * What will probably be invoiced in the next six months, each part by itself (S-2032): approved time on no invoice less
 * down payments that no invoice has taken off,
 * repeated invoices, planned hours that are left, and the rest of agreed prices. Nothing is weighted with a guess;
 * what has no rate or no day stands beside the sum.
 *
 * @phpstan-type Parts array{approved_minor: int, repeated_minor: int, planned_minor: int, agreed_minor: int, late_minor: int, sum_minor: int}
 * @phpstan-type Beside array{without_rate_minutes: int, without_days_minutes: int, agreed: list<array{currency: string, minor: int}>, agreed_hidden: bool}
 */
final class RevenueForecast
{
    public const int MONTHS = 6;

    /** Days further away than this many years are a mistake: every day between would be counted. */
    private const int YEARS = 25;

    private const array PARTS = ['approved_minor' => 0, 'repeated_minor' => 0, 'planned_minor' => 0, 'agreed_minor' => 0, 'late_minor' => 0, 'sum_minor' => 0];

    /** @var array<string, array<string, Parts>> by currency and month */
    private array $parts = [];

    /** @var Beside */
    private array $beside = ['without_rate_minutes' => 0, 'without_days_minutes' => 0, 'agreed' => [], 'agreed_hidden' => false];

    public function __construct(
        private readonly BilledWork $billed,
        private readonly ComingInvoices $coming,
        private readonly ApprovedMinutes $approved,
        private readonly ExpectedRates $rates,
        private readonly CompanyDays $days,
        private readonly CurrencySums $currencies,
    ) {}

    /**
     * @param  array<string, Project>  $projects  whose revenue the person may see
     * @param  bool  $whole  also what belongs to no project
     * @param  list<string>  $budgets  ids of the projects whose budget the person may see; a rest of an agreed price tells it
     * @param  string  $today  of the company (Y-m-d); the first month is that of the day after it
     * @return array{months: list<string>, rows: list<array<string, int|string>>, sums: list<array<string, int|string>>, total: array{currency: string, minor: int|null, months: list<array{month: string, minor: int|null}>, converted: bool, missing: list<string>}, beside: Beside}
     */
    public function of(array $projects, bool $whole, array $budgets, string $today): array
    {
        $this->parts = [];
        $this->beside = ['without_rate_minutes' => 0, 'without_days_minutes' => 0, 'agreed' => [], 'agreed_hidden' => false];
        $tomorrow = CarbonImmutable::parse($today, 'UTC')->addDay();
        $months = array_map(fn (int $i): string => $tomorrow->startOfMonth()->addMonths($i)->format('Y-m'), range(0, self::MONTHS - 1));
        $last = $tomorrow->startOfMonth()->addMonths(self::MONTHS)->subDay()->toDateString();

        $contracts = [];
        foreach ($projects === [] ? [] : Contract::query()->whereIn('project_id', array_keys($projects))->orderBy('id')->get() as $contract) {
            $contracts[$contract->id] = $contract;
        }
        $this->repeated($contracts, $whole, $tomorrow->toDateString(), $last);
        $this->downPayments($projects, $contracts, $whole, $months[0]);
        $byCurrency = [];
        foreach ($projects as $id => $project) {
            $byCurrency[$project->currency][$id] = $project;
        }
        foreach ($byCurrency as $currency => $some) {
            $this->approvedTime($some, $contracts, $currency, $months[0]);
            $this->agreed($some, $contracts, array_flip($budgets), $currency, $tomorrow->toDateString());
        }
        $this->planned(array_filter($projects, fn (Project $p): bool => $p->status !== 'closed'), $contracts, $tomorrow);

        return [...$this->sums($months, $today), 'beside' => $this->beside];
    }

    /** @param array<string, Contract> $contracts */
    private function repeated(array $contracts, bool $whole, string $from, string $last): void
    {
        foreach ($this->coming->until($last) as $invoice) {
            if ($whole || isset($contracts[$invoice['contract_id'] ?? ''])) {
                $this->add($invoice['currency'], $invoice['day'], $from, 'repeated_minor', $invoice['net_minor']);
            }
        }
    }

    /**
     * @param  array<string, Project>  $projects
     * @param  array<string, Contract>  $contracts
     */
    private function approvedTime(array $projects, array $contracts, string $currency, string $month): void
    {
        $places = WorkPackage::query()->whereIn('project_id', array_keys($projects))->pluck('project_id', 'id')->all();
        foreach ($this->billed->notInvoiced(array_keys($projects), $currency, null) as $row) {
            $project = $projects[is_string($places[$row['work_package_id']] ?? null) ? $places[$row['work_package_id']] : ''] ?? null;
            if ($project !== null && $this->byTheHour($project, $contracts[$row['contract_id'] ?? ''] ?? null)) {
                $this->add($currency, "{$month}-01", "{$month}-01", 'approved_minor', $row['sales_minor']);
                $this->beside['without_rate_minutes'] += $row['without_rate_minutes'];
            }
        }
    }

    /**
     * What was paid before is billed already: the invoice for the work asks for less. A down payment for an agreed
     * price has lowered the rest of that price.
     *
     * @param  array<string, Project>  $projects
     * @param  array<string, Contract>  $contracts
     */
    private function downPayments(array $projects, array $contracts, bool $whole, string $month): void
    {
        foreach ($this->coming->downPayments() as $paid) {
            $named = array_values(array_filter($contracts, fn (Contract $c): bool => $paid['contract_number'] === null ? $c->project_id === $paid['project_id'] : $c->number === $paid['contract_number'] && ($projects[$c->project_id]->company_id ?? null) === $paid['company_id']));
            $contract = count($named) === 1 ? $named[0] : null;
            $project = $projects[$paid['project_id'] ?? $contract->project_id ?? ''] ?? null;
            if ($project === null ? $whole : $this->byTheHour($project, $contract)) {
                $this->add($paid['currency'], "{$month}-01", "{$month}-01", 'approved_minor', -$paid['net_minor']);
            }
        }
    }

    /**
     * The rest of each agreed price in the month its contract ends; one billed by a repeated invoice is there already.
     *
     * @param  array<string, Project>  $projects
     * @param  array<string, Contract>  $contracts
     * @param  array<string, int>  $budgets  by project
     */
    private function agreed(array $projects, array $contracts, array $budgets, string $currency, string $from): void
    {
        $repeated = array_flip($this->coming->contracts());
        $asked = [];
        foreach ($contracts as $contract) {
            if (isset($projects[$contract->project_id])) {
                $project = $projects[$contract->project_id];
                $asked[$project->id] ??= ['contracts' => [], 'company' => $project->company_id];
                $asked[$project->id]['contracts'][$contract->id] = $contract->number;
            }
        }
        $invoiced = $asked === [] ? [] : $this->billed->invoiced($asked, $currency);
        $beside = 0;
        foreach ($contracts as $contract) {
            $project = $projects[$contract->project_id] ?? null;
            if ($project === null || $contract->status !== 'active' || $contract->budget_minor === null || isset($repeated[$contract->id]) || $this->byTheHour($project, $contract)) {
                continue;
            }
            if (! isset($budgets[$project->id])) {
                $this->beside['agreed_hidden'] = true;

                continue;
            }
            $left = $contract->budget_minor - ($invoiced[$project->id]['contracts'][$contract->id] ?? 0);
            if ($left <= 0) {
                continue;
            }
            if ($contract->end_date === null || ($invoiced[$project->id]['left_out'] ?? 0) > 0) {
                $beside += $left;
            } else {
                $this->add($currency, $contract->end_date->toDateString(), $from, 'agreed_minor', $left);
            }
        }
        if ($beside > 0) {
            $this->beside['agreed'][] = ['currency' => $currency, 'minor' => $beside];
        }
    }

    /**
     * Planned less approved hours of open packages by the hour, even over the working days that are left.
     *
     * @param  array<string, Project>  $projects
     * @param  array<string, Contract>  $contracts
     */
    private function planned(array $projects, array $contracts, CarbonImmutable $tomorrow): void
    {
        $from = $tomorrow->toDateString();
        $packages = $projects === [] ? [] : WorkPackage::query()->whereIn('project_id', array_keys($projects))->where('status', 'open')->where('billable', true)->where('planned_minutes', '>', 0)->orderBy('id')->get()->all();
        $done = $packages === [] ? [] : $this->approved->byWorkPackage(array_keys($projects));
        $most = $tomorrow->addYears(self::YEARS)->toDateString();
        $spans = [];
        foreach ($packages as $package) {
            $contract = $contracts[$package->contract_id ?? ''] ?? null;
            $left = ($package->planned_minutes ?? 0) - ($done[$package->id]['minutes'] ?? 0);
            if ($left <= 0 || ! $this->byTheHour($projects[$package->project_id], $contract)) {
                continue;
            }
            $end = ($package->end_date ?? $contract?->end_date)?->toDateString();
            if ($end === null || $end > $most) {
                $this->beside['without_days_minutes'] += $left;
            } else {
                $spans[] = [$package, $left, max($from, $package->start_date?->toDateString() ?? $from), $end];
            }
        }
        $working = $spans === [] || max(array_column($spans, 3)) < $from ? [] : $this->days->workingDays($from, max(array_column($spans, 3)));

        // By package and month: the days, and the minutes up to and with each of them.
        $chunks = $rows = [];
        foreach ($spans as [$package, $left, $start, $end]) {
            $days = $end < $from ? [$from] : array_values(array_filter($working, fn (string $day): bool => $day >= $start && $day <= $end));
            // Only a weekend is left: on its last day.
            $days = $days === [] ? [$end] : $days;
            $count = count($days);
            $months = [];
            foreach ($days as $i => $day) {
                $months[substr($day, 0, 7)][$day] = intdiv($left * ($i + 1), $count) - intdiv($left * $i, $count);
            }
            foreach ($months as $of) {
                $chunks[] = [$package, $of, $end < $from ? $end : null];
                foreach ([array_key_first($of), array_key_last($of)] as $day) {
                    $rows[] = $this->row($package, $day);
                }
            }
        }
        // The rate of the first and the last day of the month; only where it changes between them every day is asked.
        $rates = $this->rates->expected($rows);
        foreach ($chunks as $i => [$package, $of, $late]) {
            $days = array_keys($of);
            $each = $rates[2 * $i] === $rates[2 * $i + 1] ? array_fill(0, count($days), $rates[2 * $i]) : $this->rates->expected(array_map(fn (string $day): array => $this->row($package, $day), $days));
            $minutes = [];
            foreach ($days as $n => $day) {
                $minutes[$each[$n] ?? ''] = ($minutes[$each[$n] ?? ''] ?? 0) + $of[$day];
            }
            $currency = $projects[$package->project_id]->currency;
            foreach ($minutes as $rate => $sum) {
                if ($rate === '') {
                    $this->beside['without_rate_minutes'] += $sum;
                } else {
                    $this->add($currency, $late ?? $days[0], $from, 'planned_minor', Amount::time($sum, (string) $rate, $currency));
                }
            }
        }
    }

    /**
     * Nobody is planned for a package; the rate is that of who is responsible for it, else a rule for everybody.
     *
     * @return array{id: null, user_id: string|null, project_id: string, work_package_id: string, contract_id: string|null, job_role_id: null, date: string}
     */
    private function row(WorkPackage $package, string $day): array
    {
        return ['id' => null, 'user_id' => $package->owner_id, 'project_id' => $package->project_id, 'work_package_id' => $package->id, 'contract_id' => $package->contract_id, 'job_role_id' => null, 'date' => $day];
    }

    private function byTheHour(Project $project, ?Contract $contract): bool
    {
        return Figures::byTheHour($project, $contract?->contract_type);
    }

    /**
     * What should have come before $from stands in the first month and is marked.
     *
     * @param  'approved_minor'|'repeated_minor'|'planned_minor'|'agreed_minor'  $part
     */
    private function add(string $currency, string $day, string $from, string $part, int $minor): void
    {
        $month = substr(max($day, $from), 0, 7);
        $cell = $this->parts[$currency][$month] ?? self::PARTS;
        $cell[$part] += $minor;
        $cell['sum_minor'] += $minor;
        $cell['late_minor'] += $day < $from ? $minor : 0;
        $this->parts[$currency][$month] = $cell;
    }

    /**
     * @param  list<string>  $months
     * @return array{months: list<string>, rows: list<array<string, int|string>>, sums: list<array<string, int|string>>, total: array{currency: string, minor: int|null, months: list<array{month: string, minor: int|null}>, converted: bool, missing: list<string>}}
     */
    private function sums(array $months, string $today): array
    {
        ksort($this->parts);
        $rows = $sums = $amounts = [];
        foreach ($this->parts as $currency => $of) {
            // What comes after the last month is not said.
            $of = array_filter(array_intersect_key($of, array_flip($months)), fn (array $cell): bool => array_filter($cell) !== []);
            if ($of === []) {
                continue;
            }
            $sum = self::PARTS;
            foreach ($months as $month) {
                $cell = $of[$month] ?? self::PARTS;
                $rows[] = ['month' => $month, 'currency' => $currency, ...$cell];
                foreach (array_keys(self::PARTS) as $key) {
                    $sum[$key] += $cell[$key];
                }
                $amounts[$month][] = ['currency' => $currency, 'minor' => $cell['sum_minor']];
            }
            $sums[] = ['currency' => $currency, ...$sum];
        }
        usort($rows, fn (array $a, array $b): int => [$a['month'], $a['currency']] <=> [$b['month'], $b['currency']]);
        $all = $this->currencies->of(array_map(fn (array $s): array => ['currency' => $s['currency'], 'minor' => $s['sum_minor']], $sums), $today);

        return [
            'months' => $months, 'rows' => $rows, 'sums' => $sums,
            'total' => [
                'currency' => $all['base'], 'minor' => $all['total_minor'], 'months' => array_map(fn (string $month): array => ['month' => $month, 'minor' => $this->currencies->of($amounts[$month] ?? [], $today)['total_minor']], $months),
                'converted' => $all['converted'], 'missing' => $all['missing'],
            ],
        ];
    }
}
