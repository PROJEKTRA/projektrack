<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Projects\Contracts;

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

    /** @return array<string, list<string>> work package id => who has approved time on it (S-2038) */
    public function workers(string $projectId): array;

    /** How many people have to stand behind a sum that could tell of one of them (S-2037). */
    public function least(): int;
}
