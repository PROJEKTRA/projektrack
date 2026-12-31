<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Absences\Domain;

use App\Modules\TenantModules;
use Modules\Timesheets\Contracts\DaysOff;
use Modules\Timesheets\Contracts\PublicHolidays;
use Modules\Timesheets\Domain\NoDaysOff;

/**
 * Tells the timesheet of a person which days are off; only the person sees it.
 */
final class TimesheetDaysOff implements DaysOff, PublicHolidays
{
    public function __construct(private readonly WorkCalendar $calendar, private readonly TenantModules $modules) {}

    public function isHoliday(?string $userId, string $date): bool
    {
        return $this->modules->isEnabled('absences') && isset(Holidays::of($this->calendar->regionOn($userId, $date), (int) substr($date, 0, 4))[$date]);
    }

    public function ofCompany(string $from, string $to): array
    {
        return $this->modules->isEnabled('absences') ? $this->calendar->companyHolidays($from, $to) : [];
    }

    public function between(string $userId, string $from, string $to): array
    {
        if (! $this->modules->isEnabled('absences')) {
            return [];
        }
        // People work on holidays at times: shown, not blocked.
        $days = array_map(fn (string $name): array => ['label' => $name, 'away' => false, 'works' => false], $this->calendar->off([$userId], $from, $to)[$userId]);
        $holidays = $days;
        $rows = AbsenceDay::query()->with('request')->where('user_id', $userId)->whereDate('day', '>=', $from)->whereDate('day', '<=', $to)
            ->whereHas('request', fn ($q) => $q->where('status', 'approved'))->orderBy('id')->get();
        foreach ($rows as $row) {
            $date = $row->day->toDateString();
            $absences = $rows->filter(fn (AbsenceDay $d): bool => $d->day->toDateString() === $date);
            $away = $absences->filter(fn (AbsenceDay $d): bool => in_array($d->request->type, AbsenceRequest::awayTypes(), true));
            $whole = $away->isNotEmpty() && DayParts::fills($away->toBase(), whole: true);
            $days[$date] = [
                'label' => $absences->map(fn (AbsenceDay $d): string => __('absences:type.'.$d->request->type).($d->request->from_time === null ? '' : " {$d->request->from_time}-{$d->request->to_time}"))->unique()->implode(', '),
                'away' => $whole,
                'works' => ! $whole && ! isset($holidays[$date]),
            ];
        }

        return $days;
    }

    public function workingDays(string $userId, string $from, string $to): array
    {
        if (! $this->modules->isEnabled('absences')) {
            return (new NoDaysOff)->workingDays($userId, $from, $to);
        }
        $off = $this->between($userId, $from, $to);

        return array_values(array_filter($this->calendar->workingDays($userId, $from, $to), fn (string $day): bool => ! ($off[$day]['away'] ?? false)));
    }
}
