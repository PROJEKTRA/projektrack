<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Timesheets\Domain;

use App\Support\Lists;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Modules\Rates\Contracts\JobRoleUse;

/** The time, timers and recurring bookings that keep a work role from being deleted (S-1746). */
final class RoleHistory implements JobRoleUse
{
    public function history(array $roleIds, array $held, array $inProjects = []): array
    {
        $counts = [];
        foreach (['time_entries' => TimeEntry::query(), 'timers' => Timer::query(), 'recurring_bookings' => RecurringBooking::query()] as $kind => $query) {
            foreach ($query->whereIn('job_role_id', $roleIds)->toBase()->select('job_role_id')->selectRaw('count(*) as uses')->groupBy('job_role_id')->get() as $row) {
                if (is_string($row->job_role_id) && is_numeric($row->uses)) {
                    $counts[$row->job_role_id][$kind] = (int) $row->uses;
                }
            }
        }
        // Approved time without a job of its own takes the name of the role the person held that day,
        // and in a project the first role the person was ever given there: both explain it.
        foreach (array_keys($held + $inProjects) as $roleId) {
            // Each entry once, however many of its holders' periods and projects it matches.
            $approved = [];
            $matching = fn (Closure $where): array => TimeEntry::query()->whereNull('job_role_id')->where('status', 'approved')->where($where)->pluck('id')->all();
            foreach (array_chunk($held[$roleId] ?? [], 100) as $periods) {
                $approved = [...$approved, ...$matching(function (Builder $q) use ($periods): void {
                    foreach ($periods as $period) {
                        $q->orWhere(function (Builder $one) use ($period): void {
                            $one->where('user_id', $period['user_id'])->whereDate('work_date', '>=', $period['from']);
                            if ($period['to'] !== null) {
                                $one->whereDate('work_date', '<=', $period['to']);
                            }
                        });
                    }
                })];
            }
            foreach (array_chunk($inProjects[$roleId] ?? [], 100) as $projects) {
                $approved = [...$approved, ...$matching(function (Builder $q) use ($projects): void {
                    foreach ($projects as $in) {
                        $q->orWhere(fn (Builder $one) => $one->where('user_id', $in['user_id'])->where('project_id', $in['project_id']));
                    }
                })];
            }
            if ($approved !== []) {
                $counts[$roleId]['time_entries'] = ($counts[$roleId]['time_entries'] ?? 0) + count(array_unique(Lists::strings($approved)));
            }
        }

        return $counts;
    }

    public function assignments(array $roleIds): array
    {
        return [];
    }

    public function release(string $roleId): array
    {
        return [];
    }
}
