<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Timesheets\Contracts;

use App\Models\User;
use Illuminate\Validation\ValidationException;

/**
 * Booking from elsewhere, for example on a task (PRD-TASK-08): the minutes join
 * the cell of the person, the work package and the day, under all its rules.
 * The caller checks the permission "timesheets.book".
 */
interface TimeBooking
{
    /**
     * The jobs the person can choose from for time on a work package (S-1750), the one taken
     * where none is said first. Empty where there is nothing to choose.
     *
     * @return list<array{id: string, name: string}>
     */
    public function jobs(User $user, string $workPackageId): array;

    /**
     * @param  string|null  $jobRoleId  one of the jobs of the person in the project; null for the one taken where none is said
     * @param  bool  $toRow  add to the entry draft() names, not to the one on the contract of now (S-1842)
     * @return string id of the time entry that holds the minutes
     *
     * @throws ValidationException when the day, the work package or the month takes no time, or the person does not have the job
     */
    public function add(User $user, string $workPackageId, string $date, int $minutes, ?string $description, ?string $jobRoleId = null, bool $toRow = false): string;

    /** The entry of the person for a work package, a day and a job role that they may still change; null without one. */
    public function draft(User $user, string $workPackageId, string $date, ?string $jobRoleId = null): ?string;

    /**
     * Put another text into an entry the person may still change, in the place of the first of these that is still there.
     *
     * @param  list<string>  $texts
     * @param  bool  $onlyThere  where none of them stands any more, nothing changes; otherwise the text is added
     *
     * @throws ValidationException when the text does not fit
     */
    public function reword(User $user, string $entryId, array $texts, string $text, bool $onlyThere = false): void;

    /**
     * Take minutes of the person back out of an entry.
     *
     * @param  list<string>  $texts  what was added to its description with them: the first that is still there goes too
     *
     * @throws ValidationException when the entry is submitted or approved
     */
    public function take(User $user, string $entryId, int $minutes, array $texts = []): void;
}
