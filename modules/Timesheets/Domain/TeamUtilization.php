<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Timesheets\Domain;

use App\Audit\AuditLog;
use App\Figures\SmallGroups;
use App\Models\User;
use App\Tenancy\TenantContext;
use App\Users\Departments;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Modules\Timesheets\Contracts\PeoplePrivacy;

/**
 * The utilization of departments and of the company over twelve months (S-2036): the sum of the hours divided by the
 * sum of the available hours, never the average of the shares. Only whole percent of months that are over: with
 * minutes, or a month that still grows, two looks would tell what one person did in between. A figure is hidden for
 * who is asking when fewer than enough other people stand behind it.
 *
 * @phpstan-type Cell array{month: string, state: 'known'|'few'|'nothing', utilization_percent?: int|null, open_percent?: int|null, points?: int|null}
 * @phpstan-type TeamRow array{department: array{id: string, name: string}|null, target_percent: int|null, people: list<array{id: string, name: string}>, months: list<Cell>}
 */
final readonly class TeamUtilization
{
    public const int MONTHS = 12;

    /** Those without a department, who count for the company only. */
    private const string REST = '-';

    public function __construct(private Utilization $utilization, private Departments $departments, private PeoplePrivacy $privacy, private TenantContext $tenant, private AuditLog $audit) {}

    /** Whether the person may ask at all: with the right, or for a department they lead. */
    public function may(User $user): bool
    {
        return $user->can('timesheets.view_utilization') || array_any($this->departments->all(), fn (array $department): bool => $department['lead_id'] === $user->id);
    }

    /** @return array{step: string, least: int, months: list<array{month: string, locked: bool}>, rows: list<TeamRow>} the company first, when the person has the right for all */
    public function of(User $user): array
    {
        $first = CarbonImmutable::parse(now($this->tenant->current()->timezone)->toDateString(), 'UTC')->startOfMonth()->subMonths(self::MONTHS);
        $months = $periods = [];
        for ($i = 0; $i < self::MONTHS; $i++) {
            $month = $first->addMonths($i);
            $periods[] = [$month->toDateString(), $month->endOfMonth()->toDateString()];
            $months[] = ['month' => $month->format('Y-m'), 'locked' => TimePeriod::isLocked($month->toDateString())];
        }
        $step = $this->privacy->step();
        $all = $user->can('timesheets.view_utilization');
        $departments = array_column($this->departments->all(), null, 'id');
        $shown = $step === PeoplePrivacy::OWN ? [] : array_filter($departments, fn (array $department): bool => $all || $department['lead_id'] === $user->id);
        $names = Departments::people()->orderBy('name')->orderBy('id')->pluck('name', 'id')->all();
        $people = array_values(array_filter(Departments::people(ever: true)->pluck('id')->all(), is_string(...)));
        // Past months keep the people they had: a change of today must not show in them, or it tells of who moved.
        $then = $this->departments->on(array_column($periods, 1));

        $cells = array_fill_keys([...array_map(strval(...), array_keys($departments)), self::REST], []);
        $company = [];
        // Hidden or not is decided over the whole company, also for who sees one department only.
        foreach ($shown === [] && ! ($all && $step !== PeoplePrivacy::OWN) ? [] : $this->utilization->over($people, $periods) as $i => $shares) {
            $there = [];
            foreach ($people as $id) {
                if (($shares[$id]['available_minutes'] ?? 0) > 0 || ($shares[$id]['booked_minutes'] ?? 0) !== 0) {
                    $department = $then[$i][$id] ?? self::REST;
                    // One that is gone has no row, but its people count for the company.
                    $there[isset($departments[$department]) ? $department : self::REST][] = $id;
                }
            }
            // Each figure asks who has something in it, and who looks knows the own part.
            $with = fn (string $key): array => SmallGroups::hidden(array_map(fn (array $people): array => array_values(array_filter($people, fn (string $id): bool => $id !== $user->id && ($shares[$id][$key] ?? 0) !== 0)), $there), $this->privacy->least());
            [$customer, $open] = [$with('customer_minutes'), $with('customer_open_minutes')];
            foreach (array_keys($cells) as $group) {
                $cells[$group][] = $this->cell($months[$i], $there[$group] ?? [], $shares, in_array((string) $group, $customer['groups'], true), in_array((string) $group, $open['groups'], true));
            }
            $company[] = $this->cell($months[$i], array_merge(...array_values($there)), $shares, $customer['all'], $open['all']);
        }

        $targets = UtilizationTarget::query()->pluck('percent', 'scope')->all();
        $target = fn (string $scope): ?int => is_int($targets[$scope] ?? null) ? $targets[$scope] : null;
        $rows = $all && $company !== [] ? [['department' => null, 'target_percent' => $target(UtilizationTarget::COMPANY), 'people' => [], 'months' => $this->against($company, $target(UtilizationTarget::COMPANY))]] : [];
        foreach ($shown as $id => $department) {
            $own = $target((string) $id) ?? $target(UtilizationTarget::COMPANY);
            $rows[] = [
                'department' => ['id' => $department['id'], 'name' => $department['name']], 'target_percent' => $own,
                // Names lead to the page of a person, and only where that may be opened.
                'people' => $step === PeoplePrivacy::PEOPLE ? array_map(fn (string $person): array => ['id' => $person, 'name' => is_string($names[$person] ?? null) ? $names[$person] : ''], $department['people']) : [],
                'months' => $this->against($cells[$id] ?? [], $own),
            ];
        }

        return ['step' => $step, 'least' => $this->privacy->least(), 'months' => $months, 'rows' => $rows];
    }

    /** Sets what a department, or the company without one, wants to reach; null takes it back. */
    public function aim(User $actor, ?string $department, ?int $percent): void
    {
        $scope = $department ?? UtilizationTarget::COMPANY;
        DB::transaction(function () use ($actor, $scope, $percent): void {
            $target = UtilizationTarget::query()->where('scope', $scope)->lockForUpdate()->first();
            $before = $target?->percent;
            if ($before === $percent) {
                return;
            }
            if ($percent !== null) {
                ($target ?? new UtilizationTarget(['scope' => $scope]))->fill(['percent' => $percent])->save();
            } elseif ($target !== null) {
                $target->delete();
            }
            $this->audit->record('timesheets.utilization.target', ['departments', $scope === UtilizationTarget::COMPANY ? null : $scope], ['from' => $before, 'to' => $percent], $actor);
        });
    }

    /**
     * @param  array{month: string, locked: bool}  $month
     * @param  list<string>  $people
     * @param  array<string, array{available_minutes: int|null, assumed: bool, booked_minutes: int, customer_minutes: int, customer_open_minutes: int, open_minutes: int, booked_percent: int|null, utilization_percent: int|null}>  $shares
     * @param  bool  $few  too few for the utilization
     * @param  bool  $fewOpen  too few for what is not approved; then it is not known, and nothing of it is said
     * @return Cell
     */
    private function cell(array $month, array $people, array $shares, bool $few, bool $fewOpen): array
    {
        if ($people === [] || $few) {
            return ['month' => $month['month'], 'state' => $people === [] ? 'nothing' : 'few'];
        }
        $own = array_values(array_intersect_key($shares, array_flip($people)));
        $sum = fn (string $key): int => (int) array_sum(array_column($own, $key));
        $available = in_array(null, array_column($own, 'available_minutes'), true) ? null : $sum('available_minutes');

        return [
            'month' => $month['month'], 'state' => 'known', 'utilization_percent' => Utilization::share($sum('customer_minutes'), $available),
            // Everything in a locked month is approved.
            'open_percent' => $month['locked'] ? 0 : ($fewOpen ? null : Utilization::share($sum('customer_open_minutes'), $available)),
        ];
    }

    /**
     * How many points a month is away from the target.
     *
     * @param  list<Cell>  $cells
     * @return list<Cell>
     */
    private function against(array $cells, ?int $target): array
    {
        return array_map(fn (array $cell): array => $cell['state'] !== 'known' || $target === null ? $cell : [...$cell, 'points' => ($cell['utilization_percent'] ?? null) === null ? null : $cell['utilization_percent'] - $target], $cells);
    }
}
