<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Timesheets\Domain;

use Modules\Projects\Contracts\ApprovedMinutes;
use Modules\Projects\Contracts\BookedTime;

/**
 * Booked minutes rolled up, whatever the state of the entries; approved
 * minutes per work package (S-0942, S-0944).
 */
final class EntryTotals implements ApprovedMinutes, BookedTime
{
    public function byWorkPackage(string $projectId): array
    {
        $totals = [];
        $rows = TimeEntry::query()->where('project_id', $projectId)->where('status', 'approved')->where('work_date', '>=', ApprovedEntries::FIRST_DAY)->select('work_package_id')
            ->selectRaw('sum(duration_minutes) as minutes, sum(billable_minutes) as billable')->groupBy('work_package_id')->toBase()->get();
        foreach ($rows as $row) {
            // Whole minutes; some databases hand sums back as strings.
            if (is_string($row->work_package_id ?? null) && is_numeric($row->minutes ?? null) && is_numeric($row->billable ?? null)) {
                $totals[$row->work_package_id] = ['minutes' => (int) $row->minutes, 'billable_minutes' => (int) $row->billable];
            }
        }

        return $totals;
    }

    public function minutesByProject(array $projectIds): array
    {
        return $this->sum('project_id', $projectIds);
    }

    public function minutesByWorkPackage(string $projectId): array
    {
        return $this->sum('work_package_id', [$projectId]);
    }

    /**
     * @param  list<string>  $projectIds
     * @return array<string, int>
     */
    private function sum(string $by, array $projectIds): array
    {
        $totals = [];
        $rows = TimeEntry::query()->whereIn('project_id', $projectIds)->select($by)->selectRaw('sum(duration_minutes) as minutes')->groupBy($by)->toBase()->get();
        foreach ($rows as $row) {
            $owner = $row->{$by} ?? null;
            $minutes = $row->minutes ?? null;
            if (is_string($owner) && is_numeric($minutes)) {
                $totals[$owner] = (int) $minutes;
            }
        }

        return $totals;
    }
}
