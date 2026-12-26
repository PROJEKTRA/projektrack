<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Timesheets\Contracts;

use App\Models\User;
use Illuminate\Validation\ValidationException;

/**
 * The part of booked time that belongs to tasks (S-1842), for a module that has tasks. The entry stays what counts:
 * time on a task is always inside the entry of its person, work package, job role and day.
 */
interface TaskTimes
{
    /**
     * Time on tasks inside these entries of the person, oldest first; null where the person has no tasks to see.
     *
     * @param  list<string>  $entryIds
     * @return list<array{issue_id: string, entry_id: string, key: string|null, title: string|null, minutes: int, note: string|null}>|null key and title null: the person does not see the task any more
     */
    public function of(User $user, array $entryIds): ?array;

    /** Minutes of an entry that are on tasks. */
    public function within(string $entryId): int;

    /**
     * Set the minutes of a person on a task on a day, as long as they are not handed in; the entry changes by the difference.
     *
     * @param  string|false|null  $note  what was done; false leaves what is written
     * @return string|null id of the entry that was changed; null when nothing is left of it
     *
     * @throws ValidationException when the time is refused
     */
    public function set(User $user, string $issueId, string $workPackageId, string $date, int $minutes, string|false|null $note, ?string $jobRoleId): ?string;

    /**
     * Tasks whose time counts at one of these work packages, at most ten: by key or words, without a text those given to the person.
     *
     * @param  list<string>  $workPackageIds
     * @return list<array{id: string, key: string, title: string, work_package_id: string}>
     */
    public function find(User $user, string $text, array $workPackageIds): array;
}
