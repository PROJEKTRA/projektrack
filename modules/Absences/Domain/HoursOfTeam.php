<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Absences\Domain;

use App\Authorization\Permissions;
use App\Models\User;
use App\Modules\TenantModules;
use Carbon\CarbonImmutable;
use Modules\Timesheets\Contracts\TeamHours;
use Modules\Timesheets\Contracts\WorkedTime;

/**
 * Answers how many hours people have (PRD-ABS-07, S-2034), for load, sprints, team calendar and utilization: hours
 * to work without public holidays and company days, and without approved absences. Who has no working time counts
 * with eight hours from Monday to Friday, marked as assumed; the page of overtime counts such a day with 0 and
 * keeps its own numbers. Home office is work. Read at once for all people.
 */
final class HoursOfTeam implements TeamHours
{
    private const int DAY = 480;

    public function __construct(private readonly WorkCalendar $calendar, private readonly TenantModules $modules, private readonly WorkedTime $worked, private readonly Permissions $permissions, private readonly Absences $absences) {}

    public function between(array $userIds, string $from, string $to, ?array $within = null, ?User $for = null): ?array
    {
        $people = $this->read($userIds, $from, $to, $for);
        if ($people === null) {
            return null;
        }
        $sum = ['full' => 0, 'free' => 0];
        foreach ($people as $id => $days) {
            foreach ($days as $date => $day) {
                if (self::counts($within, $id, $date)) {
                    $sum['full'] += $day['full'];
                    $sum['free'] += $day['free'];
                }
            }
        }

        return $sum;
    }

    /** @param array<string, list<array{0: string, 1: string}>>|null $within person => first and last days that count; null for all */
    public static function counts(?array $within, string $userId, string $date): bool
    {
        return $within === null || array_any($within[$userId] ?? [], fn (array $span): bool => $date >= $span[0] && $date <= $span[1]);
    }

    public function days(array $userIds, string $from, string $to, ?User $for = null, bool $secret = false): ?array
    {
        return $this->read($userIds, $from, $to, $for, $secret);
    }

    public function waiting(User $viewer, array $userIds, string $from, string $to): array
    {
        if (! $this->modules->isEnabled('absences')) {
            return [];
        }
        $decidesOn = $this->absences->decidesOn($viewer);
        $ids = array_values(array_diff($decidesOn === null ? $userIds : array_intersect($userIds, $decidesOn), [$viewer->id]));
        $waiting = [];
        foreach ($ids === [] ? [] : AbsenceDay::query()->whereIn('user_id', $ids)->whereDate('day', '>=', $from)->whereDate('day', '<=', $to)
            ->whereHas('request', fn ($q) => $q->where('status', 'requested'))->orderBy('day')->get() as $day) {
            $waiting[$day->user_id][] = $day->day->toDateString();
        }

        return $waiting;
    }

    /**
     * @param  list<string>  $userIds
     * @return array<string, array<string, array{full: int, free: int, assumed: bool}>>|null
     */
    private function read(array $userIds, string $from, string $to, ?User $for, bool $secret = false): ?array
    {
        if (! $this->modules->isEnabled('absences')) {
            return null;
        }
        $userIds = array_values(array_unique($userIds));
        $away = [];
        foreach (AbsenceDay::query()->whereIn('user_id', $userIds)->whereDate('day', '>=', $from)->whereDate('day', '<=', $to)
            ->whereHas('request', fn ($q) => $q->where('status', 'approved')->whereIn('type', AbsenceRequest::awayTypes()))->get() as $day) {
            $away[$day->user_id][$day->day->toDateString()][] = $day;
        }

        return $this->of($this->people($userIds), $from, $to, $this->calendar->off($userIds, $from, $to), $away, $for, $secret);
    }

    /**
     * The same for who has read the people, their days off and their absences already.
     *
     * @param  iterable<User>  $people
     * @param  array<string, array<string, string>>  $off  as WorkCalendar::off() gives them
     * @param  array<string, array<string, list<AbsenceDay>>>  $away  by person and day: approved, on which the person does not work
     * @param  User|null  $for  as in between()
     * @param  bool  $secret  as in days()
     * @return array<string, array<string, array{full: int, free: int, assumed: bool}>>
     */
    public function of(iterable $people, string $from, string $to, array $off, array $away, ?User $for = null, bool $secret = false): array
    {
        $weekdays = [];
        $monday = CarbonImmutable::parse($from, 'UTC')->dayOfWeekIso - 1;
        foreach (WorkCalendar::dates($from, $to) as $i => $date) {
            $weekdays[$date] = ($monday + $i) % 7;
        }
        $here = $this->here($people, $for, $secret);
        $times = $this->calendar->timesOf(array_keys($here));
        $result = [];
        foreach ($here as $id => $spans) {
            $weeks = array_map(fn (WorkingTime $t): array => [$t->valid_from->toDateString(), $t->minutes], $times[$id] ?? []);
            $free = $off[$id] ?? [];
            $gone = $away[$id] ?? [];
            $week = null;
            $days = [];
            foreach ($weekdays as $date => $weekday) {
                // The last one that began counts.
                while ($weeks !== [] && $weeks[0][0] <= $date) {
                    $week = array_shift($weeks)[1];
                }
                $minutes = $week === null ? ($weekday < 5 ? self::DAY : 0) : ($week[$weekday] ?? 0);
                if ($minutes === 0 || isset($free[$date]) || ! self::inside($spans, $date)) {
                    continue;
                }
                $days[$date] = ['full' => $minutes, 'free' => isset($gone[$date]) ? $minutes - DayParts::minutesOff($gone[$date], $minutes) : $minutes, 'assumed' => $week === null];
            }
            $result[$id] = $days;
        }

        return $result;
    }

    /** @param list<array{0: string, 1: string}> $spans */
    private static function inside(array $spans, string $date): bool
    {
        foreach ($spans as [$first, $last]) {
            if ($date >= $first && $date <= $last) {
                return true;
            }
        }

        return false;
    }

    /**
     * From when to when people are in the company: their first and last day, never after the account was closed, and
     * not while they were away in between. Without a first day it begins with the first thing known of the person: the
     * account, a working time or time that was booked. Else somebody new would have been there in all years before.
     *
     * @param  iterable<User>  $people
     * @return array<string, list<array{0: string, 1: string}>>
     */
    private function here(iterable $people, ?User $for, bool $always): array
    {
        $here = [];
        // That a colleague leaves is told by who manages people, not by a number that falls on a day to come.
        $secret = $for !== null && ! $this->permissions->allows($for, 'core.users.manage');
        $today = $this->calendar->today();
        $people = [...$people];
        $unknown = array_values(array_map(fn (User $person): string => $person->id, array_filter($people, fn (User $person): bool => $person->first_day === null)));
        $booked = $unknown === [] ? [] : $this->worked->firstDays($unknown);
        $times = $unknown === [] ? [] : WorkingTime::query()->whereIn('user_id', $unknown)->orderByDesc('valid_from')->get()->mapWithKeys(fn (WorkingTime $time): array => [$time->user_id => $time->valid_from->toDateString()])->all();
        foreach ($people as $person) {
            $known = array_filter([$person->created_at === null ? null : $this->calendar->dayOf($person->created_at), $times[$person->id] ?? null, $booked[$person->id] ?? null]);
            $last = $person->last_day?->toDateString();
            $closed = $person->deactivated_at === null ? '9999-12-31' : $this->calendar->dayOf($person->deactivated_at);
            $here[$person->id] = [[$person->first_day?->toDateString() ?? ($known === [] ? '' : min($known)), min($closed, $last === null || ($last >= $today && ($always || ($secret && $person->id !== $for->id))) ? $closed : $last)]];
        }
        foreach (AwayPeriod::query()->whereIn('user_id', array_keys($here))->orderBy('first_day')->get() as $gap) {
            $spans = [];
            foreach ($here[$gap->user_id] ?? [] as [$first, $last]) {
                array_push($spans, [$first, min($last, $gap->first_day->subDay()->toDateString())], [max($first, $gap->last_day->addDay()->toDateString()), $last]);
            }
            $here[$gap->user_id] = $spans;
        }

        return $here;
    }

    public function usual(array $userIds, string $from, string $to, ?User $for = null): array
    {
        return array_map(fn (array $days): int => array_sum(array_column($days, 'full')), $this->of($this->people($userIds), $from, $to, $this->calendar->off($userIds, $from, $to), [], $for));
    }

    /**
     * @param  list<string>  $userIds
     * @return iterable<User>
     */
    private function people(array $userIds): iterable
    {
        return User::query()->whereIn('id', $userIds)->get(['id', 'tenant_id', 'first_day', 'last_day', 'deactivated_at', 'created_at']);
    }
}
