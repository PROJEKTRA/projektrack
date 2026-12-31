<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Timesheets\Domain;

use App\Models\User;
use App\Privacy\PersonalRecords;
use App\Support\Lists;
use Modules\Projects\Contracts\JobRoleCatalog;
use Modules\Projects\Contracts\ProjectDirectory;

/** Booked time of a person (S-1765, S-1766). It belongs to the accounts, so it stays without the name. */
final readonly class PersonalTime implements PersonalRecords
{
    public function __construct(private ProjectDirectory $projects, private JobRoleCatalog $jobs, private PrivacyOfPeople $privacy) {}

    public function area(): string
    {
        return 'timesheets';
    }

    public function export(User $person): array
    {
        $time = TimeEntry::query()->where('user_id', $person->id)->orderBy('work_date')->orderBy('id')->get();
        $regular = RecurringBooking::query()->where('user_id', $person->id)->orderBy('id')->get();
        $timers = Timer::query()->where('user_id', $person->id)->get();
        $packages = $this->projects->workPackages(array_values(array_unique([...Lists::strings($time->pluck('work_package_id')), ...Lists::strings($regular->pluck('work_package_id')), ...Lists::strings($timers->pluck('work_package_id'))])));
        $projects = $this->projects->projects(Lists::strings($time->pluck('project_id')->unique()->values()));
        $jobs = array_column($this->jobs->options(), 'name', 'id');
        $package = fn (string $id): ?string => isset($packages[$id]) ? "{$packages[$id]['code']} {$packages[$id]['name']}" : null;

        return [
            'time' => array_values($time->map(fn (TimeEntry $e): array => [
                'day' => $e->work_date->toDateString(), 'minutes' => $e->duration_minutes, 'project' => isset($projects[$e->project_id]) ? "{$projects[$e->project_id]['number']} {$projects[$e->project_id]['name']}" : null,
                'work_package' => $package($e->work_package_id), 'text' => $e->description, 'state' => $e->status, 'returned_because' => $e->reject_reason, 'corrected_because' => $e->correction_reason,
                'minutes_for_the_client' => $e->billable_minutes, 'job' => $jobs[$e->job_role_id ?? ''] ?? null, 'handed_in' => $e->submitted_at?->toIso8601ZuluString(), 'approved' => $e->approved_at?->toIso8601ZuluString(),
            ])->all()),
            'recurring' => array_values($regular->map(fn (RecurringBooking $r): array => ['work_package' => $package($r->work_package_id), 'minutes' => $r->minutes, 'text' => $r->description, 'from' => $r->valid_from->toDateString(), 'to' => $r->valid_to?->toDateString()])->all()),
            'running_timer' => array_values($timers->map(fn (Timer $t): array => ['work_package' => $package($t->work_package_id), 'since' => $t->started_at->toIso8601ZuluString(), 'text' => $t->description])->all()),
            // Who opened the utilization of this person in the last year (S-2037).
            'looks_at_utilization' => $this->privacy->looksAt($person),
        ];
    }

    public function open(User $person): array
    {
        $time = TimeEntry::query()->where('user_id', $person->id);
        $open = [];
        foreach ([
            ['open', true, (clone $time)->where('status', 'submitted')->count()],
            ['left', false, (clone $time)->whereIn('status', TimeEntry::EDITABLE)->count()],
            ['timer', false, Timer::query()->where('user_id', $person->id)->count()],
        ] as [$what, $waits, $count]) {
            if ($count > 0) {
                $open[] = ['text' => __("timesheets:privacy.{$what}", ['count' => $count]), 'waits' => $waits];
            }
        }

        return $open;
    }

    public function forget(User $person, string $former): void
    {
        Timer::query()->where('user_id', $person->id)->delete();
        RecurringBooking::query()->where('user_id', $person->id)->delete();
        CapturedTime::query()->where('user_id', $person->id)->delete();
    }
}
