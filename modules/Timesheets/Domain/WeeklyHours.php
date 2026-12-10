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

        // Summed per day in the database (at most 84 rows) and filtered on the plain
        // column so the date index applies: the dashboard stays fast with many entries.
        $rows = TimeEntry::query()
            ->when($person !== null, fn ($q) => $q->where('user_id', $person?->id))
            ->where('work_date', '>=', $labels[0])->where('work_date', '<', $first->addWeeks(self::WEEKS)->toDateString())
            ->groupBy('work_date')
            // Not billable is what was worked beyond the billed minutes; rounding up never makes it negative.
            ->selectRaw('work_date, SUM(billable_minutes) AS billable, SUM(CASE WHEN duration_minutes > billable_minutes THEN duration_minutes - billable_minutes ELSE 0 END) AS other')
            ->toBase()->get();
        /** @var object{work_date: string, billable: int|string|null, other: int|string|null} $row */
        foreach ($rows as $row) {
            $day = CarbonImmutable::createFromFormat('!Y-m-d', substr((string) $row->work_date, 0, 10), 'UTC') ?? $first;
            $week = intdiv((int) $first->diffInDays($day, true), 7);
            $billable[$week] += (int) $row->billable;
            $other[$week] += (int) $row->other;
        }

        return ['labels' => $labels, 'billable' => array_values($billable), 'other' => array_values($other)];
    }
}
