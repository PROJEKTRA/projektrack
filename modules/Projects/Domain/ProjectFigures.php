<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Projects\Domain;

use App\Authorization\Permissions;
use App\Figures\Figure;
use App\Figures\FigureList;
use App\Figures\FigureSource;
use App\Models\User;
use Modules\Crm\Contracts\CompanyDirectory;
use Modules\Projects\Contracts\PeopleMinutes;

/**
 * The figures of projects in the list of all figures (S-2044): the line Figures has for a project, under the names
 * reports use. Nothing is counted here.
 *
 * @phpstan-import-type FigureRow from FigureSource
 *
 * @phpstan-type Explained array{key: string, unit: string, state: 'known'|'not_known', value: int|null, parts: list<array{key: string, name: string, sign: int, value: int|null}>, lacks: list<array{what: string, count: int}>}
 */
final readonly class ProjectFigures implements FigureSource
{
    private const array EVERY = ['project', 'customer', 'person', 'month'];

    private const array SUMS = ['project', 'customer', 'month'];

    private const array SALES = ['projects.view', 'rates.view_sales'];

    private const array COST = ['projects.view', 'rates.view_cost'];

    /** What an income lacks: values, invoices left out, a price for time on no contract, a contract for the price. */
    private const array INCOME = ['income_without_sales', 'invoices_left_out', 'unpriced_minutes', 'without_contract'];

    /**
     * Each figure: its unit, its name in the line of the project, what it is asked by, and the counts of the line that
     * say what is missing in it.
     *
     * @var array<string, array{0: 'minutes'|'amount'|'percent'|'number', 1: string, 2: list<'project'|'customer'|'person'|'month'>, 3?: list<string>}>
     */
    private const array FIGURES = [
        'planned_minutes' => ['minutes', 'planned_minutes', ['project', 'customer']],
        'booked_minutes' => ['minutes', 'booked_minutes', self::EVERY],
        'approved_minutes' => ['minutes', 'approved_minutes', self::EVERY],
        'billable_minutes' => ['minutes', 'billable_minutes', self::EVERY],
        'left_minutes' => ['minutes', 'left_minutes', ['project']],
        'deviation_minutes' => ['minutes', 'deviation_minutes', ['project']],
        'deviation_percent' => ['percent', 'deviation_percent', ['project']],
        'percent_complete' => ['percent', 'percent_complete', ['project']],
        'value_of_time' => ['amount', 'sales_minor', self::SUMS, ['without_sales']],
        'planned_cost' => ['amount', 'planned_cost_minor', ['project', 'customer']],
        'cost_of_time' => ['amount', 'cost_minor', self::SUMS, ['without_cost']],
        'purchased' => ['amount', 'purchased_minor', self::SUMS],
        'own_expenses' => ['amount', 'own_expenses_minor', self::SUMS, ['own_expenses_other']],
        'own_expenses_in_cost' => ['amount', 'own_expenses_counted_minor', self::SUMS, ['own_expenses_missing']],
        'cost' => ['amount', 'cost_total_minor', self::SUMS, ['without_cost', 'own_expenses_missing']],
        'deviation_cost' => ['amount', 'deviation_cost_minor', ['project'], ['without_cost', 'own_expenses_missing']],
        'deviation_cost_percent' => ['percent', 'deviation_cost_percent', ['project'], ['without_cost', 'own_expenses_missing']],
        'income' => ['amount', 'income_minor', self::SUMS, self::INCOME],
        'margin' => ['amount', 'margin_minor', self::SUMS, [...self::INCOME, 'without_cost', 'own_expenses_missing']],
        'margin_percent' => ['percent', 'margin_percent', ['project', 'month'], [...self::INCOME, 'without_cost', 'own_expenses_missing']],
        'budget' => ['amount', 'budget_minor', ['project', 'customer']],
        'budget_used' => ['amount', 'used_minor', ['project', 'customer'], ['without_sales', 'expenses_not_counted']],
        'budget_left' => ['amount', 'left_minor', ['project', 'customer'], ['without_sales', 'expenses_not_counted']],
        'expenses_passed_on' => ['amount', 'expenses_minor', ['project', 'customer'], ['expenses_not_counted']],
    ];

    /** What a figure is made of, a part that is taken away with -1 (S-2045); the parts of the income depend on its contracts. */
    private const array PARTS = [
        'left_minutes' => ['planned_minutes' => 1, 'approved_minutes' => -1],
        'deviation_minutes' => ['approved_minutes' => 1, 'planned_minutes' => -1],
        'cost' => ['cost_of_time' => 1, 'purchased' => 1, 'own_expenses_in_cost' => 1],
        'deviation_cost' => ['cost' => 1, 'planned_cost' => -1],
        'margin' => ['income' => 1, 'cost_of_time' => -1, 'purchased' => -1, 'own_expenses_in_cost' => -1],
        'budget_used' => ['value_of_time' => 1, 'expenses_passed_on' => 1],
        'budget_left' => ['budget' => 1, 'value_of_time' => -1, 'expenses_passed_on' => -1],
    ];

    /** Counts of the line that say the same of another part of it. */
    private const array SAME = ['income_without_sales' => 'without_sales', 'own_expenses_missing' => 'own_expenses_other'];

    /** How things stand today: a plan, what is left of it and a budget know no period. */
    private const array TODAY = ['planned_minutes', 'left_minutes', 'deviation_minutes', 'deviation_percent', 'percent_complete', 'planned_cost', 'deviation_cost', 'deviation_cost_percent', 'budget', 'budget_used', 'budget_left', 'expenses_passed_on'];

    private const array PERMISSIONS = [
        'value_of_time' => self::SALES,
        'planned_cost' => self::COST, 'cost_of_time' => self::COST, 'purchased' => self::COST, 'own_expenses' => self::COST, 'own_expenses_in_cost' => self::COST, 'cost' => self::COST, 'deviation_cost' => self::COST, 'deviation_cost_percent' => self::COST,
        'income' => [...self::SALES, 'rates.view_cost'], 'margin' => [...self::SALES, 'rates.view_cost'], 'margin_percent' => [...self::SALES, 'rates.view_cost'],
        'budget' => [...self::SALES, 'projects.budget.view'], 'budget_used' => [...self::SALES, 'projects.budget.view'], 'budget_left' => [...self::SALES, 'projects.budget.view'], 'expenses_passed_on' => [...self::SALES, 'projects.budget.view'],
    ];

    public function __construct(
        private Projects $projects,
        private Figures $figures,
        private PeopleMinutes $people,
        private Permissions $permissions,
        private CompanyDirectory $companies,
    ) {}

    public static function addTo(FigureList $list): void
    {
        foreach (self::FIGURES as $key => [$unit, , $by]) {
            $permissions = self::PERMISSIONS[$key] ?? ['projects.view'];
            $list->add('projects', self::class, new Figure($key, $unit, $by, $permissions, count($permissions) > 1 ? ['rates:read'] : [], ['timesheets:read'], ! in_array($key, self::TODAY, true)));
        }
    }

    /** @return array<string, list<string>> names in the line of a project => the figures that say them, and what counts what is missing */
    public static function fields(): array
    {
        $fields = [];
        foreach (self::FIGURES as $key => $figure) {
            $fields[$figure[1]][] = $key;
            foreach ($figure[3] ?? [] as $count) {
                $fields[$count][] = $key;
            }
        }

        return $fields;
    }

    /**
     * How the figures of one project are made (S-2045): the value and the state of each as in the list of figures, its
     * parts, and what is missing in it.
     *
     * @param  array<string, int|null>  $line  of Figures
     * @param  array<string, array<string, int|null>>  $contracts  of Figures, by contract
     * @return list<Explained> without those the person may not see
     */
    public function explained(Project $project, array $line, array $contracts): array
    {
        $rows = [];
        foreach ($this->rowsOf(array_keys(self::FIGURES), [$project], [$project->id => ['project' => ['id' => $project->id, 'name' => $project->name], 'customer' => ['id' => $project->company_id, 'name' => '']]], [$project->id => $line]) as $row) {
            if (! ($row['left_out'] ?? false)) {
                $rows[$row['figure']] = $row['value'];
            }
        }
        $explained = [];
        foreach ($rows as $key => $value) {
            $lacks = [];
            foreach ($value === null ? self::gaps(array_intersect_key($line, array_flip(self::FIGURES[$key][3] ?? []))) : [] as $what => $count) {
                $lacks[] = ['what' => $what, 'count' => $count];
            }
            $parts = [];
            foreach (self::PARTS[$key] ?? [] as $part => $sign) {
                // Nothing of it is no part; one whose value is not known is.
                if (array_key_exists($part, $rows) && ($rows[$part] !== 0 || $part === 'income')) {
                    $parts[] = ['key' => $part, 'name' => (string) __("projects:figure.{$part}"), 'sign' => $sign, 'value' => $rows[$part]];
                }
            }
            $explained[] = [
                'key' => $key, 'unit' => self::FIGURES[$key][0], 'state' => $value === null ? 'not_known' : 'known', 'value' => $value,
                'parts' => $key === 'income' ? self::income($value, $rows['value_of_time'] ?? null, $contracts) : $parts,
                'lacks' => $lacks,
            ];
        }

        return $explained;
    }

    /**
     * What the counts of a line say is missing, each thing once; time without a contract in minutes.
     *
     * @param  array<string, int|null>  $line
     * @return array<string, int>
     */
    public static function gaps(array $line): array
    {
        $gaps = [];
        foreach (array_unique(array_merge(...array_values(array_map(fn (array $figure): array => $figure[3] ?? [], self::FIGURES)))) as $count) {
            if (($line[$count] ?? 0) !== 0) {
                $what = self::SAME[$count] ?? $count;
                $gaps[$what] = max($gaps[$what] ?? 0, abs($line[$count] ?? 0));
            }
        }

        return $gaps;
    }

    /**
     * The value of the time by the hour, and what was invoiced where a price is agreed.
     *
     * @param  array<string, array<string, int|null>>  $contracts
     * @return list<array{key: string, name: string, sign: int, value: int|null}>
     */
    private static function income(?int $income, ?int $time, array $contracts): array
    {
        $agreed = array_filter($contracts, fn (array $c): bool => ($c['margin_from_invoices'] ?? 0) === 1);
        if ($agreed === []) {
            return [['key' => 'value_of_time', 'name' => (string) __('projects:figure.value_of_time'), 'sign' => 1, 'value' => $time]];
        }
        $invoiced = array_sum(array_map(fn (array $c): int => $c['invoiced_net_minor'] ?? 0, $agreed));

        return [
            ['key' => 'income_hourly', 'name' => (string) __('projects:figure.income_hourly'), 'sign' => 1, 'value' => $income === null ? null : $income - $invoiced],
            ['key' => 'income_invoiced', 'name' => (string) __('projects:figure.income_invoiced'), 'sign' => 1, 'value' => $invoiced],
        ];
    }

    public function rows(array $keys, bool $people, array $periods, User $user): array
    {
        $projects = array_values($this->projects->visibleTo($user)->orderBy('name')->orderBy('id')->get()->all());
        FigureList::fits(count($keys) * count($periods) * count($projects));
        $customers = $this->companies->names(array_values(array_unique(array_map(fn (Project $p): string => $p->company_id, $projects))));
        $of = [];
        foreach ($projects as $project) {
            $of[$project->id] = ['project' => ['id' => $project->id, 'name' => $project->name], 'customer' => ['id' => $project->company_id, 'name' => $customers[$project->company_id] ?? '']];
        }
        if ($people) {
            return $this->ofPeople($keys, $of, $periods, $user);
        }
        // How things stand today is the same in each period.
        $today = array_values(array_intersect($keys, self::TODAY));
        $standing = $today === [] ? [] : $this->rowsOf($today, $projects, $of, $this->figures->lines($projects, $user));
        $inPeriod = array_values(array_diff($keys, self::TODAY));
        if ($inPeriod === []) {
            return array_map(fn (): array => $standing, $periods);
        }
        // Values and booked hours are read only when something asked for needs them.
        $values = array_intersect_key(self::PERMISSIONS, array_flip($inPeriod)) !== [];

        return array_map(fn (array $lines): array => [...$standing, ...$this->rowsOf($inPeriod, $projects, $of, $lines)], $this->figures->periods($projects, $user, $periods, $values, in_array('booked_minutes', $inPeriod, true)));
    }

    /**
     * @param  list<string>  $keys
     * @param  list<Project>  $projects
     * @param  array<string, array{project: array{id: string, name: string}, customer: array{id: string, name: string}}>  $of
     * @param  array<string, array<string, int|null>>  $lines
     * @return list<FigureRow>
     */
    private function rowsOf(array $keys, array $projects, array $of, array $lines): array
    {
        $rows = [];
        foreach ($projects as $project) {
            $line = $lines[$project->id] ?? [];
            foreach ($keys as $key) {
                [$unit, $field, , $counts] = [...self::FIGURES[$key], []];
                // Not in the line: the person may not see it in this project, or it has no such budget.
                if (! array_key_exists($field, $line)) {
                    if ($project->budget_minor !== null || ! in_array($key, ['budget', 'budget_used', 'budget_left', 'expenses_passed_on'], true)) {
                        $rows[] = ['figure' => $key, 'of' => $of[$project->id], 'currency' => $unit === 'amount' ? $project->currency : null, 'value' => null, 'missing' => 0, 'left_out' => true];
                    }

                    continue;
                }
                $missing = 0;
                foreach ($counts as $count) {
                    // Hours without a price are one thing that is missing, not as many as they have minutes.
                    $missing += $count === 'unpriced_minutes' ? min(1, abs($line[$count] ?? 0)) : $line[$count] ?? 0;
                }
                // Every one of these is a sum with a gap while something is missing in it, but income and margin know which gaps matter.
                $gap = $missing > 0 && ! in_array($key, ['income', 'margin', 'margin_percent'], true);
                $value = $gap ? null : $line[$field];
                $rows[] = ['figure' => $key, 'of' => $of[$project->id], 'currency' => $unit === 'amount' ? $project->currency : null, 'value' => $value, 'missing' => $value === null ? $missing : 0];
            }
        }

        return $rows;
    }

    /**
     * The own time, and that of others in projects whose time the person approves, when the company shows figures of
     * single people to this person (S-2037).
     *
     * @param  list<string>  $keys
     * @param  array<string, array{project: array{id: string, name: string}, customer: array{id: string, name: string}}>  $of
     * @param  list<array{0: string, 1: string}>  $periods
     * @return list<list<FigureRow>>
     */
    private function ofPeople(array $keys, array $of, array $periods, User $user): array
    {
        $approves = array_filter($of, fn (string $id): bool => $this->permissions->allows($user, 'timesheets.approve', $id), ARRAY_FILTER_USE_KEY);
        $found = array_map(fn (array $period): array => $this->people->byPerson(array_keys($of), ...$period), $periods);
        $others = [];
        foreach ($found as $minutes) {
            $others += array_merge(...array_values(array_intersect_key($minutes, $approves)));
        }
        unset($others[$user->id]);
        $shown = $others === [] ? [] : $this->people->shownTo($user, array_map(strval(...), array_keys($others)));
        $names = User::query()->whereIn('id', [$user->id, ...$shown])->pluck('name', 'id')->all();

        return array_map(function (array $minutes) use ($keys, $of, $approves, $names, $user): array {
            $rows = [];
            foreach ($of as $id => $project) {
                foreach ($minutes[$id] ?? [] as $person => $sums) {
                    $name = $names[$person] ?? null;
                    if ($person !== $user->id && (! isset($approves[$id]) || $name === null)) {
                        continue;
                    }
                    foreach ($keys as $key) {
                        $rows[] = ['figure' => $key, 'of' => [...$project, 'person' => ['id' => $person, 'name' => is_string($name) ? $name : '']], 'currency' => null, 'value' => $sums[substr($key, 0, -strlen('_minutes'))] ?? 0, 'missing' => 0];
                    }
                }
            }

            return $rows;
        }, $found);
    }
}
