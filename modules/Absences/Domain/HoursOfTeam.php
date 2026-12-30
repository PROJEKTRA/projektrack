<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Absences\Domain;

use App\Modules\TenantModules;
use Illuminate\Support\Collection;
use Modules\Timesheets\Contracts\TeamHours;

/**
 * Answers how many hours a team has (PRD-ABS-07). Who has no working time
 * of their own counts with eight hours from Monday to Friday.
 *
 * shortcut: a few queries per person; read all at once when teams get large.
 */
final class HoursOfTeam implements TeamHours
{
    private const int DAY = 480;

    public function __construct(private readonly WorkCalendar $calendar, private readonly TenantModules $modules) {}

    public function between(array $userIds, string $from, string $to): ?array
    {
        if (! $this->modules->isEnabled('absences')) {
            return null;
        }
        $off = [];
        $days = AbsenceDay::query()->whereIn('user_id', $userIds)->whereDate('day', '>=', $from)->whereDate('day', '<=', $to)
            ->whereHas('request', fn ($q) => $q->where('status', 'approved')->whereIn('type', AbsenceRequest::awayTypes()))->get();
        foreach ($days as $day) {
            ($off[$day->user_id][$day->day->toDateString()] ??= new Collection)->push($day);
        }
        $sum = ['full' => 0, 'free' => 0];
        foreach ($userIds as $id) {
            $times = $this->calendar->times($id);
            foreach ($this->calendar->workingDays($id, $from, $to) as $date) {
                $minutes = WorkingTime::minutesOn($times, $date) ?? self::DAY;
                $sum['full'] += $minutes;
                $sum['free'] += $minutes - DayParts::minutesOff($off[$id][$date] ?? null, $minutes);
            }
        }

        return $sum;
    }

    public function usual(array $userIds, string $from, string $to): array
    {
        $sums = [];
        foreach ($userIds as $id) {
            $times = $this->calendar->times($id);
            $sums[$id] = array_sum(array_map(fn (string $date): int => WorkingTime::minutesOn($times, $date) ?? self::DAY, $this->calendar->workingDays($id, $from, $to)));
        }

        return $sums;
    }
}
