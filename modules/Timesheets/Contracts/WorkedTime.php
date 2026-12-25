<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Timesheets\Contracts;

/**
 * Booked minutes of a person per day, whatever their state, corrections included.
 */
interface WorkedTime
{
    /** @return array<string, int> date => minutes; days without time are missing */
    public function minutesByDay(string $userId, string $from, string $to): array;

    /**
     * The last day these people handed in hours for, or the end of the last locked month; null without one.
     *
     * @param  list<string>  $userIds
     */
    public function settledUntil(array $userIds): ?string;
}
