<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Absences\Domain;

use App\Modules\TenantModules;
use Modules\Timesheets\Contracts\DaysOff;
use Modules\Timesheets\Contracts\PublicHolidays;

/**
 * Tells the timesheet of a person which days are off; only the person sees it.
 */
final class TimesheetDaysOff implements DaysOff, PublicHolidays
{
    public function __construct(private readonly WorkCalendar $calendar, private readonly TenantModules $modules) {}

    public function isHoliday(?string $userId, string $date): bool
    {
        return $this->modules->isEnabled('absences') && isset(Holidays::of($userId === null ? $this->calendar->region() : $this->calendar->regions([$userId])[$userId], (int) substr($date, 0, 4))[$date]);
    }

    public function between(string $userId, string $from, string $to): array
    {
        if (! $this->modules->isEnabled('absences')) {
            return [];
        }
        // People work on holidays at times: shown, not blocked.
        $days = array_map(fn (string $name): array => ['label' => $name, 'away' => false, 'works' => false], $this->calendar->daysOff($this->calendar->regions([$userId])[$userId], $from, $to));
        $rows = AbsenceDay::query()->with('request')->where('user_id', $userId)->whereDate('day', '>=', $from)->whereDate('day', '<=', $to)
            ->whereHas('request', fn ($q) => $q->where('status', 'approved'))->orderBy('id')->get();
        foreach ($rows as $row) {
            $date = $row->day->toDateString();
            $absences = $rows->filter(fn (AbsenceDay $d): bool => $d->day->toDateString() === $date);
            $away = $absences->filter(fn (AbsenceDay $d): bool => in_array($d->request->type, AbsenceRequest::awayTypes(), true))->sum('halves');
            $days[$date] = [
                'label' => $absences->map(fn (AbsenceDay $d): string => (string) __('absences:type.'.$d->request->type))->unique()->implode(', '),
                'away' => $away >= 2,
                'works' => $away < 2 && ! isset($days[$date]),
            ];
        }

        return $days;
    }
}
