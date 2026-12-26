<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Timesheets\Domain;

use Modules\Timesheets\Contracts\BookingRoles;

final class NoBookingRoles implements BookingRoles
{
    public function of(string $userId, string $projectId): array
    {
        return [];
    }

    public function ofAll(string $userId, array $projectIds): array
    {
        return [];
    }

    public function first(string $userId, string $projectId): ?string
    {
        return null;
    }

    public function names(array $ids): array
    {
        return [];
    }

    public function enabled(): bool
    {
        return false;
    }

    public function heldOn(string $userId, string $projectId, string $date): array
    {
        return [];
    }
}
