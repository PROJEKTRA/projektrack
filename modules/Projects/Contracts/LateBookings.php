<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Projects\Contracts;

use Carbon\CarbonImmutable;

/**
 * Booked working time up to the end of a period, and the part that was entered after the period had closed (BL-119),
 * answered by the time tracking module. "Entered" is the day an entry was first created. What was added to or taken from
 * an entry of that time later is said apart (S-1848). Changes are added up by person, day and work package, whatever the
 * job role, and only the rest is named (S-2041): what was put back, or emptied and entered again, is nothing. A late entry
 * in the place of time that was taken away counts with it as one change, not as a late entry.
 */
interface LateBookings
{
    /**
     * Whole minutes and entries of one project, whatever the state of the entries, a correction with its sign:
     * everything worked on the days up to $to (Y-m-d, included), and of it what was first entered at or after $closedAt.
     *
     * @param  CarbonImmutable  $closedAt  the first instant after the period, as the company counts its days (UTC)
     * @return array{booked_minutes: int, late_entries: int, late_minutes: int, added_minutes: int, taken_minutes: int, known_from: CarbonImmutable|null} known_from: changes before that instant are not known
     */
    public function upTo(string $projectId, string $to, CarbonImmutable $closedAt): array;
}
