<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\Controlling\Domain;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/** Periods that move on with the day (S-2048), in days of the company. */
final class MovingPeriod
{
    public const array NAMES = ['this_week', 'last_week', 'this_month', 'last_month', 'this_quarter', 'last_quarter', 'this_year', 'last_year', 'last_12_months'];

    /**
     * @param  string  $today  Y-m-d in the time zone of the company
     * @return array{0: string, 1: string} first and last day, both included
     */
    public static function days(string $name, string $today): array
    {
        $day = CarbonImmutable::parse($today, 'UTC');
        [$from, $to] = match ($name) {
            // Weeks begin on Monday, as those of the timesheet.
            'this_week' => [$day->startOfWeek(CarbonInterface::MONDAY), $day->startOfWeek(CarbonInterface::MONDAY)->addDays(6)],
            'last_week' => [$day->startOfWeek(CarbonInterface::MONDAY)->subWeek(), $day->startOfWeek(CarbonInterface::MONDAY)->subDay()],
            'last_month' => [$day->startOfMonth()->subMonth(), $day->startOfMonth()->subDay()],
            'this_quarter' => [$day->startOfQuarter(), $day->endOfQuarter()],
            'last_quarter' => [$day->startOfQuarter()->subMonths(3), $day->startOfQuarter()->subDay()],
            'this_year' => [$day->startOfYear(), $day->endOfYear()],
            'last_year' => [$day->startOfYear()->subYear(), $day->startOfYear()->subDay()],
            // The month that runs is the last of them, as in the charts of the start page.
            'last_12_months' => [$day->startOfMonth()->subMonths(11), $day->endOfMonth()],
            default => [$day->startOfMonth(), $day->endOfMonth()],
        };

        return [$from->toDateString(), $to->toDateString()];
    }
}
