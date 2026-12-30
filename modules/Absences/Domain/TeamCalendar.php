<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Absences\Domain;

use App\Authorization\Permissions;
use App\Authorization\ProjectMemberships;
use App\Models\User;
use App\Users\Departments;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Modules\Projects\Contracts\ProjectDirectory;

/**
 * A month, or a few from it, of the people the viewer may see, and how many of them work on each day (S-1843).
 * Others are told "absent", not why.
 *
 * @phpstan-type Day array{date: string, weekend: bool, planned: int, there: int}
 */
final class TeamCalendar
{
    /** People shown at once. */
    private const int PEOPLE = 200;

    public function __construct(
        private readonly Absences $absences,
        private readonly WorkCalendar $calendar,
        private readonly ProjectDirectory $projects,
        private readonly ProjectMemberships $memberships,
        private readonly Permissions $permissions,
        private readonly Departments $departments,
        private readonly HoursOfTeam $hours,
    ) {}

    /** @return list<array{id: string, name: string}> active projects whose people the viewer may choose: their own, and those they may open */
    public function projects(User $viewer): array
    {
        $all = $this->projects->active();
        if (! $this->permissions->allows($viewer, 'projects.view')) {
            $own = array_flip($this->permissions->projectIds($viewer));
            $all = array_filter($all, fn (array $p): bool => isset($own[$p['id']]));
        }

        return array_values(array_map(fn (array $p): array => ['id' => $p['id'], 'name' => "{$p['number']} {$p['name']}"], $all));
    }

    /** @return list<array{id: string, name: string}> departments with somebody the viewer sees (S-1855) */
    public function departments(User $viewer): array
    {
        return $this->departments->of(fn (): Builder => $this->absences->visibleTo($viewer));
    }

    /**
     * A year of the same people: for each month the half days of each sort of absence, and the minutes of those by the hour.
     *
     * @return array{more: bool, days: list<Day>, people: list<array{id: string, name: string, months: list<array{month: string, away: array<string, int>, elsewhere: array<string, int>, waiting: int, minutes: int, waiting_minutes: int}>}>}
     */
    public function year(User $viewer, int $year, ?string $projectId = null, ?string $departmentId = null): array
    {
        $all = $this->month($viewer, "{$year}-01", 12, $projectId, $departmentId);
        $people = [];
        foreach ($all['people'] as $person) {
            $away = $elsewhere = array_fill(1, 12, []);
            $waiting = $minutes = $waitingMinutes = array_fill(1, 12, 0);
            foreach ($person['absences'] as $date => $absences) {
                $n = (int) substr($date, 5, 2);
                foreach ($absences as $absence) {
                    $halves = $absence['half'] ? 1 : 2;
                    if ($absence['minutes'] !== null) {
                        if ($absence['waiting']) {
                            $waitingMinutes[$n] = ($waitingMinutes[$n] ?? 0) + $absence['minutes'];
                        } else {
                            $minutes[$n] = ($minutes[$n] ?? 0) + $absence['minutes'];
                        }
                    } elseif (AbsenceRequest::TYPES[$absence['type']]['works'] ?? false) {
                        // At work, only not here: no day absent, as in the numbers of a day; asked for or decided.
                        $elsewhere[$n][$absence['type']] = ($elsewhere[$n][$absence['type']] ?? 0) + $halves;
                    } elseif ($absence['waiting']) {
                        $waiting[$n] = ($waiting[$n] ?? 0) + $halves;
                    } else {
                        $away[$n][$absence['type']] = ($away[$n][$absence['type']] ?? 0) + $halves;
                    }
                }
            }
            $people[] = ['id' => $person['id'], 'name' => $person['name'], 'months' => array_map(fn (int $n): array => ['month' => sprintf('%d-%02d', $year, $n), 'away' => $away[$n] ?? [], 'elsewhere' => $elsewhere[$n] ?? [], 'waiting' => $waiting[$n] ?? 0, 'minutes' => $minutes[$n] ?? 0, 'waiting_minutes' => $waitingMinutes[$n] ?? 0], range(1, 12))];
        }

        return ['more' => $all['more'], 'days' => $all['days'], 'people' => $people];
    }

    /**
     * "planned" and "there" of a day are half days of the people shown: who would work, and who does. Who may not know
     * the sort of an absence counts every one as not there, or the number would tell it. Who is away for hours is there.
     *
     * "hours" of the period without and with absences only for the person and who may know the sort of an absence: hours that stay would tell it.
     *
     * @return array{more: bool, days: list<Day>, people: list<array{id: string, name: string, off: array<string, string>, hours?: array{full: int, free: int, assumed: bool}, absences: array<string, list<array{id: string|null, type: string, half: bool, from_time: string|null, to_time: string|null, minutes: int|null, waiting: bool, deputy: bool}>>}>}
     */
    public function month(User $viewer, string $month, int $months = 1, ?string $projectId = null, ?string $departmentId = null): array
    {
        $start = CarbonImmutable::parse("{$month}-01", 'UTC');
        [$from, $to] = [$start->toDateString(), $start->addMonths($months - 1)->endOfMonth()->toDateString()];
        // Of a project those who were in it then, each on their days (S-2034).
        $within = $projectId === null ? null : $this->memberships->membersBetween([$projectId], $from, $to);
        $people = $this->absences->visibleTo($viewer)->when($within !== null, fn ($q) => $q->whereIn('id', array_keys($within ?? [])))
            ->when($departmentId !== null, fn ($q) => $q->where('department_id', $departmentId))->orderBy('name')->orderBy('id')->limit(self::PEOPLE + 1)->get();
        $more = $people->count() > self::PEOPLE;
        $people = $people->take(self::PEOPLE);
        $ids = array_values($people->map(fn (User $u): string => $u->id)->all());
        $off = $this->calendar->off($ids, $from, $to);
        $rows = [];
        $away = [];
        $decidesOn = $this->absences->decidesOn($viewer);
        $gone = [];
        foreach (AbsenceDay::query()->with('request')->whereIn('user_id', $ids)->whereDate('day', '>=', $from)->whereDate('day', '<=', $to)->orderBy('day')->orderBy('id')->get() as $day) {
            [$id, $request] = [$day->user_id, $day->request];
            $decides = $viewer->id !== $id && ($decidesOn === null || in_array($id, $decidesOn, true));
            $status = $request->status;
            $waiting = $status === 'requested';
            // A request nobody decided on yet is between the person and who decides.
            if ($waiting && $viewer->id !== $id && ! $decides) {
                continue;
            }
            [$date, $type] = [$day->day->toDateString(), $this->absences->typeFor($viewer, $request, $decides)];
            $rows[$id][$date][] = ['id' => $decides ? $day->request_id : null, 'type' => $type, 'half' => $day->halves === 1, 'from_time' => $request->from_time, 'to_time' => $request->to_time, 'minutes' => $day->minutes, 'waiting' => $waiting, 'deputy' => $decides && $this->absences->hasDeputy($request)];
            if (! $waiting && ! (AbsenceRequest::TYPES[$type]['works'] ?? false)) {
                $away[$id][$date] = min(2, ($away[$id][$date] ?? 0) + $day->halves);
            }
            // For who may not know the sort, $type does not tell whether the person works.
            if ($status === 'approved' && ! AbsenceRequest::TYPES[$request->type]['works']) {
                $gone[$id][$date][] = $day;
            }
        }

        $reasons = $this->permissions->allows($viewer, 'absences.view_reasons');
        $work = $this->hours->of($people, $from, $to, $off, $gone, $viewer);
        foreach ($within === null ? [] : $work as $id => $dates) {
            $work[$id] = array_filter($dates, fn (string $date): bool => HoursOfTeam::counts($within, $id, $date), ARRAY_FILTER_USE_KEY);
        }

        return [
            // More people than the page shows.
            'more' => $more,
            'days' => self::days(WorkCalendar::dates($from, $to), $work, $away),
            'people' => array_values($people->map(fn (User $u): array => ['id' => $u->id, 'name' => $u->name, 'off' => $off[$u->id], 'absences' => $rows[$u->id] ?? [],
                ...($reasons || $u->id === $viewer->id ? ['hours' => ['full' => array_sum(array_column($work[$u->id] ?? [], 'full')), 'free' => array_sum(array_column($work[$u->id] ?? [], 'free')), 'assumed' => in_array(true, array_column($work[$u->id] ?? [], 'assumed'), true)]] : []),
            ])->all()),
        ];
    }

    /**
     * @param  list<string>  $dates
     * @param  array<string, array<string, mixed>>  $work  the days each person works
     * @param  array<string, array<string, int>>  $away  half days by person and day
     * @return list<Day>
     */
    private static function days(array $dates, array $work, array $away): array
    {
        $planned = $there = array_fill_keys($dates, 0);
        foreach ($work as $id => $days) {
            foreach (array_keys($days) as $date) {
                $planned[$date] = ($planned[$date] ?? 0) + 2;
                $there[$date] = ($there[$date] ?? 0) + 2 - ($away[$id][$date] ?? 0);
            }
        }

        return array_map(fn (string $date): array => ['date' => $date, 'weekend' => WorkCalendar::isWeekend($date), 'planned' => $planned[$date] ?? 0, 'there' => $there[$date] ?? 0], $dates);
    }
}
