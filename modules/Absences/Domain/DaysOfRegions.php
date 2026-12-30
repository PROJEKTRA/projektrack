<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Absences\Domain;

use Modules\Absences\Contracts\HolidayRegions;

final class DaysOfRegions implements HolidayRegions
{
    public function regions(): array
    {
        return Holidays::REGIONS;
    }

    public function daysOff(string $region, string $from, string $to, bool $companyDays): array
    {
        $days = [];
        for ($year = (int) substr($from, 0, 4); $year <= (int) substr($to, 0, 4); $year++) {
            $days = [...$days, ...array_keys(Holidays::of($region, $year))];
        }
        if ($companyDays) {
            foreach (CompanyDay::query()->whereDate('day', '>=', $from)->whereDate('day', '<=', $to)->get() as $day) {
                $days[] = $day->day->toDateString();
            }
        }
        $days = array_values(array_unique(array_filter($days, fn (string $day): bool => $day >= $from && $day <= $to)));
        sort($days);

        return $days;
    }
}
