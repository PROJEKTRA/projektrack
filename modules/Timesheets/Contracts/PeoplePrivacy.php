<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Timesheets\Contracts;

use App\Models\User;

/**
 * Who sees figures of single people (S-2037). Everything that shows figures of people asks here: utilization, load,
 * reports, dashboards, files, mails and the API.
 */
interface PeoplePrivacy
{
    /** Only the own figures. How every installation starts: the company switches more on itself. */
    public const string OWN = 'own';

    /** Groups of enough people, without names. */
    public const string TEAMS = 'teams';

    /** Single people too, for those with the right. */
    public const string PEOPLE = 'people';

    /** @return self::OWN|self::TEAMS|self::PEOPLE */
    public function step(): string;

    /** The least number of people behind a figure of a group, never below 3. */
    public function least(): int;

    /** Whether the viewer may see figures of this person; of oneself always. */
    public function mayLook(User $viewer, User $person): bool;

    /** Writes down that the viewer looked at figures of these people: once a day for each two. */
    public function looked(User $viewer, User ...$people): void;
}
