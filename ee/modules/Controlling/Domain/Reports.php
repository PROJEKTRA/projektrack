<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\Controlling\Domain;

use App\Authorization\Permissions;
use App\Figures\FigureList;
use App\I18n\Strings;
use App\Models\User;
use App\Support\NumberTable;
use App\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Modules\Timesheets\Domain\TeamUtilization;

/**
 * The fixed reports (S-2049): tables of figures from the one list, asked for whoever reads them, at that moment. A
 * column of a figure the person may not see is not there; a report without its own figure is not there at all.
 *
 * @phpstan-import-type FigureValue from FigureList
 * @phpstan-import-type NumberColumn from NumberTable
 * @phpstan-import-type NumberRow from NumberTable
 * @phpstan-import-type Choice from Cards
 *
 * @phpstan-type Report array{key: string, name: string, about: string, of: list<string>}
 * @phpstan-type Table array{key: string, name: string, about: string, from: string, to: string, of: string|null, columns: list<NumberColumn>, rows: list<NumberRow>, totals: list<NumberRow>, notes: list<string>}
 */
final readonly class Reports
{
    public const array KEYS = ['hours_by_project', 'margin_by_customer', 'utilization_by_month', 'income_by_month'];

    /**
     * What the rows are, the figures of the columns with the one the report is about first, and what it can be narrowed to.
     *
     * @var array<string, array{0: 'project'|'customer'|'month', 1: string, 2: list<string>, 3: list<string>}>
     */
    private const array FIGURES = [
        'hours_by_project' => ['project', 'booked_minutes', ['booked_minutes', 'approved_minutes', 'billable_minutes'], ['customer']],
        'margin_by_customer' => ['customer', 'margin', ['income', 'cost', 'margin'], ['project']],
        'utilization_by_month' => ['month', 'utilization', ['available_minutes', 'customer_minutes', 'utilization'], []],
        'income_by_month' => ['month', 'value_of_time', ['value_of_time', 'income'], ['project', 'customer']],
    ];

    public function __construct(private FigureList $figures, private Cards $cards, private TeamUtilization $teams, private Permissions $permissions, private TenantContext $tenant) {}

    /** @return list<Report> those the person may open */
    public function for(User $user): array
    {
        $choices = $this->cards->choices($user);
        $reports = [];
        foreach (self::FIGURES as $key => [, $main, , $of]) {
            $teams = $key === 'utilization_by_month' && isset($choices[Cards::TEAMS]);
            if ($teams || isset($choices[$main])) {
                $reports[] = ['key' => $key, 'name' => __("controlling:reports.{$key}"), 'about' => __($teams ? 'controlling:reports.utilization_by_month_teams_about' : "controlling:reports.{$key}_about"), 'of' => $of];
            }
        }

        return $reports;
    }

    /** Today in the time zone of the company, "2027-03-05". */
    public function today(): string
    {
        return now($this->tenant->current()->timezone)->toDateString();
    }

    /** Whether the person may open this report now, for a mail that comes without being asked for (S-1924). */
    public function mayOpen(User $user, string $key, ?string $of): bool
    {
        return $this->mayLook($user) && $this->find($key, $user, $of) !== null;
    }

    /** The right to the pages of this module, in the whole company or in one project at least. */
    public function mayLook(User $user): bool
    {
        return in_array('controlling.view', $this->permissions->anywhere($user), true);
    }

    /** @return array{0: Report, 1: string|null}|null the report and the name of what it is narrowed to; null for anything the person may not see */
    private function find(string $key, User $user, ?string $of): ?array
    {
        $report = array_find($this->for($user), fn (array $r): bool => $r['key'] === $key);
        $name = $of === null ? null : ($this->cards->names([$of], $user)[$of] ?? null);

        return $report === null || ($of !== null && ($name === null || ! in_array(explode(':', $of)[0], $report['of'], true))) ? null : [$report, $name];
    }

    /**
     * @param  string|null  $of  only this one, "customer:<id>" or "project:<id>"
     * @return Table
     */
    public function table(string $key, User $user, string $from, string $to, ?string $of = null): array
    {
        [$report, $name] = $this->find($key, $user, $of) ?? throw new ModelNotFoundException;
        $choices = $this->cards->choices($user);
        $found = $key === 'utilization_by_month' && isset($choices[Cards::TEAMS]) ? $this->ofTeams($user, $from, $to) : $this->ofFigures($key, $choices, $user, $from, $to, $of);

        return ['key' => $key, 'name' => $report['name'], 'about' => $report['about'], 'from' => $from, 'to' => $to, 'of' => $name, ...$found];
    }

    /**
     * @param  array<string, Choice>  $choices
     * @return array{columns: list<NumberColumn>, rows: list<NumberRow>, totals: list<NumberRow>, notes: list<string>}
     */
    private function ofFigures(string $key, array $choices, User $user, string $from, string $to, ?string $of): array
    {
        [$part, , $figures] = self::FIGURES[$key];
        $shown = array_values(array_filter($figures, fn (string $figure): bool => isset($choices[$figure])));
        [$kind, $id] = [...explode(':', $of ?? ''), ''];
        $values = $this->figures->values($user, $shown, array_values(array_unique([$part, ...($of === null ? [] : [$kind])])), $from, $to);

        /** @var array<string, array{name: string, currency: string|null, values: array<string, int|null>}> $lines */
        $lines = [];
        $leftOut = [];
        foreach ($values as $value) {
            $about = match ($kind) {
                'project' => $value['project'] ?? null,
                'customer' => $value['customer'] ?? null,
                default => null,
            };
            if ($about !== null && $about['id'] !== $id) {
                continue;
            }
            $row = match ($part) {
                'project' => $value['project'] ?? null,
                'customer' => $value['customer'] ?? null,
                default => ['id' => $value['month'] ?? '', 'name' => $value['month'] ?? ''],
            } ?? ['id' => '', 'name' => ''];
            $currency = $value['currency'] ?? null;
            $lines["{$row['id']}|{$currency}"] ??= ['name' => $row['name'], 'currency' => $currency, 'values' => []];
            $lines["{$row['id']}|{$currency}"]['values'][$value['figure']] = $value['value'];
            $leftOut[$value['figure']][] = $value['left_out'] ?? 0;
        }
        if ($part !== 'month') {
            uasort($lines, fn (array $a, array $b): int => [mb_strtolower($a['name']), $a['currency']] <=> [mb_strtolower($b['name']), $b['currency']]);
        }
        // A project or customer with nothing in the period has no row, and a year of nothing no months.
        $something = array_filter($lines, fn (array $line): bool => array_any($line['values'], fn (?int $value): bool => $value !== 0));
        $lines = $part === 'month' && $something !== [] ? $lines : $something;
        $rows = [];
        /** @var array<string, array{cells: list<int|null>, currency: string|null}> $totals */
        $totals = [];
        $empty = 0;
        foreach ($lines as $line) {
            $cells = [];
            foreach ($shown as $figure) {
                // Not known, or not for this person in any of these projects: empty, never 0.
                $cells[] = $line['values'][$figure] ?? null;
            }
            $empty += count(array_filter($cells, is_null(...)));
            $rows[] = ['cells' => [$line['name'], ...$cells], 'currency' => $line['currency']];
            // One sum for each currency, of the rows as they stand here; with a part not known it is not known.
            $sum = $totals[(string) $line['currency']]['cells'] ?? array_fill(0, count($shown), 0);
            foreach ($cells as $i => $cell) {
                $sum[$i] = $sum[$i] === null || $cell === null ? null : $sum[$i] + $cell;
            }
            $totals[(string) $line['currency']] = ['cells' => $sum, 'currency' => $line['currency']];
        }
        ksort($totals);
        $strings = app(Strings::class);
        $sums = [];
        foreach ($totals as $row) {
            $cells = [];
            foreach ($shown as $i => $figure) {
                // Shares are not added up.
                $cells[] = $choices[$figure]['unit'] === 'percent' ? '' : ($row['cells'][$i] ?? null);
            }
            $sums[] = ['cells' => [$strings->get('controlling:reports.total'), ...$cells], 'currency' => $row['currency']];
        }
        $out = $leftOut === [] ? 0 : max(array_map(fn (array $counts): int => $part === 'month' ? max($counts) : array_sum($counts), $leftOut));

        return [
            'columns' => [$this->column("controlling:cards.by.{$part}"), ...array_map(fn (string $figure): array => $this->column($choices[$figure]['name'], $choices[$figure]['unit']), $shown)],
            'rows' => $rows, 'totals' => $sums,
            'notes' => [
                ...($key === 'income_by_month' && count($rows) > 1 ? [$strings->get('controlling:reports.months_rounded')] : []),
                ...($empty > 0 ? [$strings->get('controlling:reports.empty_cells', ['count' => $empty])] : []), ...($out > 0 ? [$strings->get('controlling:cards.left_out', ['count' => $out])] : []),
            ],
        ];
    }

    /**
     * Departments and the company, in the months that are over.
     *
     * @return array{columns: list<NumberColumn>, rows: list<NumberRow>, totals: list<NumberRow>, notes: list<string>}
     */
    private function ofTeams(User $user, string $from, string $to): array
    {
        $rows = [];
        $few = $empty = 0;
        foreach ($this->teams->of($user)['rows'] as $row) {
            foreach ($row['months'] as $cell) {
                if ($cell['state'] === 'nothing' || $cell['month'] < substr($from, 0, 7) || $cell['month'] > substr($to, 0, 7)) {
                    continue;
                }
                $value = $cell['state'] === 'few' ? null : ($cell['utilization_percent'] ?? null);
                $few += $cell['state'] === 'few' ? 1 : 0;
                $empty += $cell['state'] !== 'few' && $value === null ? 1 : 0;
                $rows[] = ['cells' => [$row['department']['name'] ?? __('controlling:cards.company'), $cell['month'], $value], 'currency' => null];
            }
        }

        return [
            'columns' => [$this->column('controlling:cards.by.department'), $this->column('controlling:cards.by.month'), $this->column(__('controlling:cards.team_utilization'), 'percent')],
            'rows' => $rows, 'totals' => [],
            'notes' => [
                __('controlling:reports.months_over'),
                ...($few > 0 ? [__('controlling:reports.few_cells', ['count' => $few])] : []), ...($empty > 0 ? [__('controlling:reports.empty_cells', ['count' => $empty])] : []),
            ],
        ];
    }

    /** @return NumberColumn */
    private function column(string $name, string $unit = 'text'): array
    {
        return match ($unit) {
            'text' => ['name' => __($name), 'kind' => 'text', 'beside' => ''],
            'minutes' => ['name' => $name, 'kind' => 'minutes', 'beside' => __('controlling:reports.hours_minutes')],
            'amount' => ['name' => $name, 'kind' => 'amount', 'beside' => __('controlling:reports.currency')],
            default => ['name' => $name.' (%)', 'kind' => 'percent', 'beside' => ''],
        };
    }
}
