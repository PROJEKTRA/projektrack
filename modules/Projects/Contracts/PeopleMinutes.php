<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Projects\Contracts;

use App\Models\User;

/** Time of several projects by person (S-2044). The module that keeps the time implements it. */
interface PeopleMinutes
{
    /**
     * Minutes on the days from $from to $to (Y-m-d), both included, a correction with its sign: all of them, and of
     * these the approved ones and what of them is for the customer.
     *
     * @param  list<string>  $projectIds
     * @return array<string, array<string, array{booked: int, approved: int, billable: int}>> project id => user id => minutes
     */
    public function byPerson(array $projectIds, string $from, string $to): array;

    /**
     * Those of these people whose own figures the viewer may see (S-2037). Each of them is written down as looked at,
     * so ask only for what is given out.
     *
     * @param  list<string>  $userIds
     * @return list<string>
     */
    public function shownTo(User $viewer, array $userIds): array;

    /**
     * Those of these people for whom nobody has set how long they work, so eight hours a day are assumed (S-2045).
     *
     * @param  list<string>  $userIds
     * @return list<string>
     */
    public function withoutWorkingTime(array $userIds, string $day): array;
}
