<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Projects\Domain;

use App\Models\User;
use Carbon\CarbonImmutable;
use Modules\Projects\Contracts\BookedTime;
use Modules\Projects\Contracts\LateBookings;
use Modules\Projects\Contracts\PeopleMinutes;

final class NoBookedTime implements BookedTime, LateBookings, PeopleMinutes
{
    public function byPerson(array $projectIds, string $from, string $to): array
    {
        return [];
    }

    public function minutesByProject(array $projectIds): array
    {
        return [];
    }

    public function minutesByWorkPackage(string $projectId): array
    {
        return [];
    }

    public function minutesByProjectInPeriod(string $projectId, string $from, string $to): int
    {
        return 0;
    }

    public function upTo(string $projectId, string $to, CarbonImmutable $closedAt): array
    {
        return ['booked_minutes' => 0, 'late_entries' => 0, 'late_minutes' => 0, 'added_minutes' => 0, 'taken_minutes' => 0, 'known_from' => null];
    }

    public function shownTo(User $viewer, array $userIds): array
    {
        return [];
    }

    public function withoutWorkingTime(array $userIds, string $day): array
    {
        return [];
    }
}
