<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Timesheets\Contracts;

use App\Models\User;
use Illuminate\Validation\ValidationException;

/**
 * The one timer of a person, run for a task (S-1756). When it stops, wherever that is,
 * TaskTimeBooked says what was booked. The caller checks the permission "timesheets.book".
 */
interface TaskTimer
{
    /**
     * A running timer is stopped and booked first.
     *
     * @param  string  $title  what the time entry says, for example the key and the title of the task
     * @return int the minutes booked for the one that ran
     *
     * @throws ValidationException when the work package takes no time today, or the time so far cannot be booked
     */
    public function startOn(User $user, string $workPackageId, string $issueId, string $title, ?string $jobRoleId = null): int;

    /** @return array{issue_id: string|null, started_at: string}|null the running timer; without a task when it runs on a work package */
    public function state(User $user): ?array;

    /**
     * @return int the minutes booked
     *
     * @throws ValidationException when the time cannot be booked; the timer goes on then
     */
    public function stop(User $user, ?string $description, ?string $endedAt = null): int;
}
