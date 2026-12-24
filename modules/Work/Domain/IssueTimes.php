<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Work\Domain;

use App\Models\User;
use App\Modules\TenantModules;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Timesheets\Contracts\TimeBooking;
use Modules\Timesheets\Contracts\TimeEntryDropped;

/**
 * Time on tasks (PRD-TASK-08): it goes into the timesheet of the person on the
 * work package of the task, and from there into controlling like all other time.
 */
final class IssueTimes
{
    public function __construct(private readonly TenantModules $modules, private readonly TenantContext $tenant) {}

    /** The work package time of a task counts at: its own, else the one of the task above. */
    public function package(Issue $issue): ?string
    {
        for ($at = $issue, $step = 0; $at !== null && $step < 3; $step++) {
            if ($at->work_package_id !== null) {
                return $at->work_package_id;
            }
            $at = $at->parent_id === null ? null : Issue::query()->find($at->parent_id);
        }

        return null;
    }

    public function open(User $user): bool
    {
        return $this->modules->isEnabled('timesheets') && $user->can('timesheets.book');
    }

    /** @return list<array{id: string, name: string}> the job roles to choose from, the one taken where none is said first; empty without a choice (S-1750) */
    public function roles(?string $package, User $user): array
    {
        return $package === null || ! $this->open($user) ? [] : app(TimeBooking::class)->jobs($user, $package);
    }

    public function book(Issue $issue, string $key, string $date, int $minutes, ?string $note, User $user, ?string $jobRoleId = null): IssueTime
    {
        abort_unless($this->open($user), 403);
        $package = $this->package($issue) ?? throw ValidationException::withMessages(['minutes' => __('work:errors.no_package')]);

        return DB::transaction(function () use ($issue, $key, $date, $minutes, $note, $package, $user, $jobRoleId): IssueTime {
            $entry = app(TimeBooking::class)->add($user, $package, $date, $minutes, "{$key}: ".($note ?? $issue->title), $jobRoleId);

            return IssueTime::query()->create(['issue_id' => $issue->id, 'user_id' => $user->id, 'work_date' => $date, 'minutes' => $minutes, 'note' => $note, 'time_entry_id' => $entry]);
        }, 3);
    }

    /** Take the own time back, out of the timesheet too, as long as it was not submitted. */
    public function remove(IssueTime $time, User $user): void
    {
        abort_unless($time->user_id === $user->id && $this->open($user), 403);
        DB::transaction(function () use ($time, $user): void {
            app(TimeBooking::class)->take($user, $time->time_entry_id, $time->minutes);
            $time->delete();
        }, 3);
    }

    /** Somebody emptied the cell in the timesheet: nothing was worked after all. */
    public function dropped(TimeEntryDropped $event): void
    {
        if ($event->cause === 'emptied') {
            IssueTime::query()->where('time_entry_id', $event->entryId)->delete();
        }
    }

    /** Minutes of a task, its parts included. */
    public function sum(Issue $issue): int
    {
        return (int) IssueTime::query()->whereIn('issue_id', Issue::query()->whereKey($issue->id)->orWhere('parent_id', $issue->id)->select('id'))->sum('minutes');
    }

    public function today(User $user): string
    {
        return now($user->timezone ?? $this->tenant->current()->timezone)->toDateString();
    }
}
