<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\Controlling\Domain;

use Carbon\CarbonImmutable;

/** Periods that move on with the day (S-2048), in days of the company. */
final class MovingPeriod
{
    public const array NAMES = ['this_month', 'last_month', 'this_quarter', 'last_quarter', 'this_year', 'last_year', 'last_12_months'];

    /**
     * @param  string  $today  Y-m-d in the time zone of the company
     * @return array{0: string, 1: string} first and last day, both included
     */
    public static function days(string $name, string $today): array
    {
        $day = CarbonImmutable::parse($today, 'UTC');
        [$from, $to] = match ($name) {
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
