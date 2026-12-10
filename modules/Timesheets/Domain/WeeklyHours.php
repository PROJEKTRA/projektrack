<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Timesheets\Domain;

use App\Models\User;
use Carbon\CarbonImmutable;

/**
 * Booked minutes per week for the dashboard chart: the last weeks up to the
 * current one, billable and not billable apart. Weeks begin on Monday.
 */
final class WeeklyHours
{
    public const int WEEKS = 12;

    /**
     * @param  string  $today  local date of the viewer, Y-m-d
     * @param  User|null  $person  only the entries of this person; null for everybody
     * @return array{labels: list<string>, billable: list<int>, other: list<int>}
     */
    public function last(string $today, ?User $person): array
    {
        [$monday] = Timesheets::week($today);
        $first = CarbonImmutable::createFromFormat('!Y-m-d', $monday, 'UTC')?->subWeeks(self::WEEKS - 1) ?? CarbonImmutable::now('UTC');
        $labels = [];
        for ($i = 0; $i < self::WEEKS; $i++) {
            $labels[] = $first->addWeeks($i)->toDateString();
        }
        $billable = array_fill(0, self::WEEKS, 0);
        $other = array_fill(0, self::WEEKS, 0);

        $rows = TimeEntry::query()
            ->when($person !== null, fn ($q) => $q->where('user_id', $person?->id))
            ->whereDate('work_date', '>=', $labels[0])->whereDate('work_date', '<=', $first->addWeeks(self::WEEKS)->subDay()->toDateString())
            ->get(['work_date', 'duration_minutes', 'billable_minutes']);
        foreach ($rows as $row) {
            $week = intdiv((int) $first->diffInDays(CarbonImmutable::parse($row->work_date->toDateString(), 'UTC'), true), 7);
            $billable[$week] += $row->billable_minutes;
            // Not billable is what was worked beyond the billed minutes; rounding up never makes it negative.
            $other[$week] += max(0, $row->duration_minutes - $row->billable_minutes);
        }

        return ['labels' => $labels, 'billable' => array_values($billable), 'other' => array_values($other)];
    }
}
