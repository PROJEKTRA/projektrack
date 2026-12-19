<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Projects\Contracts;

use Carbon\CarbonImmutable;

/**
 * Booked working time up to the end of a period, and the part that was entered after the period had closed (BL-119),
 * answered by the time tracking module. "Entered" is the day an entry was first created: an entry that was merged with
 * or edited after that keeps its first entry date, so time added to it later is not counted as late (known limit).
 */
interface LateBookings
{
    /**
     * Whole minutes and entries of one project, whatever the state of the entries, a correction with its sign:
     * everything worked on the days up to $to (Y-m-d, included), and of it what was first entered at or after $closedAt.
     *
     * @param  CarbonImmutable  $closedAt  the first instant after the period, as the company counts its days (UTC)
     * @return array{booked_minutes: int, late_entries: int, late_minutes: int}
     */
    public function upTo(string $projectId, string $to, CarbonImmutable $closedAt): array;
}
