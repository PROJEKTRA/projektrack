<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Timesheets\Domain;

use Carbon\CarbonImmutable;
use Modules\Timesheets\Contracts\DaysOff;
use Modules\Timesheets\Contracts\PublicHolidays;

final class NoDaysOff implements DaysOff, PublicHolidays
{
    public function isHoliday(?string $userId, string $date): bool
    {
        return false;
    }

    public function ofCompany(string $from, string $to): array
    {
        return [];
    }

    public function between(string $userId, string $from, string $to): array
    {
        return [];
    }

    public function workingDays(string $userId, string $from, string $to): array
    {
        $days = [];
        for ($day = CarbonImmutable::parse($from, 'UTC'); $day->year < 10000 && $day->toDateString() <= $to; $day = $day->addDay()) {
            if (! $day->isWeekend()) {
                $days[] = $day->toDateString();
            }
        }

        return $days;
    }
}
