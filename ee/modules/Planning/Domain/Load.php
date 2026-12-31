<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\Planning\Domain;

use App\I18n\Week;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\JoinClause;
use Modules\Timesheets\Contracts\TeamHours;

/**
 * What is planned for people, from the kept days (S-1926), beside the hours they have. Whether a viewer may see it of
 * a person is asked by the caller, before.
 *
 * @phpstan-type Row array{user: string, project: string, day: string, tentative: bool, minutes: int}
 * @phpstan-type WeekLoad array{from: string, to: string, available: int|null, planned: int}
 */
final readonly class Load
{
    public function __construct(private TeamHours $hours) {}

    /**
     * @param  list<string>  $userIds
     * @param  string|null  $except  an allocation that is left out, because it is just being changed
     * @return list<Row> added up for each person, project and day
     */
    public function rows(array $userIds, string $from, string $to, ?string $except = null): array
    {
        $rows = [];
        // The days were stored as they are compared here, without a time.
        foreach ($userIds === [] ? [] : AllocationDay::query()->join('planning_allocations as a', fn (JoinClause $join): JoinClause => $join->on('a.id', 'planning_days.allocation_id')->on('a.tenant_id', 'planning_days.tenant_id'))
            ->whereIn('a.user_id', $userIds)->where('planning_days.day', '>=', $from)->where('planning_days.day', '<=', $to)
            ->when($except !== null, fn (Builder $q) => $q->where('a.id', '!=', $except))
            ->groupBy('a.user_id', 'a.project_id', 'planning_days.day', 'a.tentative')->orderBy('planning_days.day')
            ->selectRaw('a.user_id, a.project_id, planning_days.day as day, a.tentative, sum(planning_days.minutes) as total')->toBase()->get() as $row) {
            if (is_string($row->user_id ?? null) && is_string($row->project_id ?? null) && is_string($row->day ?? null) && is_numeric($row->total ?? null)) {
                $rows[] = ['user' => $row->user_id, 'project' => $row->project_id, 'day' => substr($row->day, 0, 10), 'tentative' => filter_var($row->tentative ?? false, FILTER_VALIDATE_BOOLEAN), 'minutes' => (int) $row->total];
            }
        }

        return $rows;
    }

    /**
     * Whole weeks of the company that touch the period.
     *
     * @param  list<string>  $userIds
     * @return array<string, array{days: array<string, array{free: int, planned: int}>, weeks: list<WeekLoad>}> by person; "days" only those with hours to work or a plan, empty hours when nobody keeps absences
     */
    public function of(array $userIds, string $from, string $to, User $viewer, ?string $except = null): array
    {
        $weeks = [];
        for ($week = Week::first(CarbonImmutable::parse($from, 'UTC')); $week->year < 10000 && $week->toDateString() <= $to; $week = $week->addWeek()) {
            $weeks[] = [$week->toDateString(), $week->addDays(6)->toDateString()];
        }
        if ($weeks === []) {
            return [];
        }
        [$first, $last] = [$weeks[0][0], $weeks[count($weeks) - 1][1]];
        $hours = $this->hours->days($userIds, $first, $last, $viewer);
        $planned = [];
        foreach ($this->rows($userIds, $first, $last, $except) as $row) {
            $planned[$row['user']][$row['day']] = ($planned[$row['user']][$row['day']] ?? 0) + $row['minutes'];
        }
        $load = [];
        foreach ($userIds as $id) {
            $days = [];
            foreach ($hours[$id] ?? [] as $day => $own) {
                $days[$day] = ['free' => $own['free'], 'planned' => 0];
            }
            foreach ($planned[$id] ?? [] as $day => $minutes) {
                $days[$day] = ['free' => $days[$day]['free'] ?? 0, 'planned' => $minutes];
            }
            $load[$id] = ['days' => $days, 'weeks' => array_map(function (array $week) use ($days, $hours): array {
                $in = array_filter($days, fn (string $day): bool => $day >= $week[0] && $day <= $week[1], ARRAY_FILTER_USE_KEY);

                return ['from' => $week[0], 'to' => $week[1], 'available' => $hours === null ? null : array_sum(array_column($in, 'free')), 'planned' => array_sum(array_column($in, 'planned'))];
            }, $weeks)];
        }

        return $load;
    }
}
