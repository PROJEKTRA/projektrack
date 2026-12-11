<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Absences\Domain;

use Carbon\CarbonImmutable;

/**
 * Public holidays by region, computed for any year (S-0998).
 */
final class Holidays
{
    public const array REGIONS = ['none', 'ba_fbih', 'de_bw'];

    /** Same day every year. */
    private const array FIXED = [
        'ba_fbih' => ['01-01' => 'new_year', '01-02' => 'new_year', '03-01' => 'independence', '05-01' => 'labour', '05-02' => 'labour', '11-25' => 'statehood'],
        'de_bw' => ['01-01' => 'new_year', '01-06' => 'epiphany', '05-01' => 'labour', '10-03' => 'unity', '11-01' => 'all_saints', '12-25' => 'christmas', '12-26' => 'christmas_second'],
    ];

    /** Days after Easter Sunday. */
    private const array EASTER = [
        'de_bw' => [-2 => 'good_friday', 1 => 'easter_monday', 39 => 'ascension', 50 => 'whit_monday', 60 => 'corpus_christi'],
    ];

    /** @return array<string, string> date => key of absences:holiday.* */
    public static function of(string $region, int $year): array
    {
        $days = [];
        foreach (self::FIXED[$region] ?? [] as $day => $key) {
            $days["{$year}-{$day}"] = $key;
        }
        foreach (self::EASTER[$region] ?? [] as $offset => $key) {
            $days[self::easter($year)->addDays($offset)->toDateString()] = $key;
        }
        if ($region === 'ba_fbih') {
            // A Sunday among the two days of New Year or of Labour Day makes the day after them a holiday;
            // other Sundays are not moved by law, and what the government decides is entered as a company day.
            foreach (['01' => 'new_year', '05' => 'labour'] as $month => $key) {
                if (CarbonImmutable::parse("{$year}-{$month}-01", 'UTC')->isSunday() || CarbonImmutable::parse("{$year}-{$month}-02", 'UTC')->isSunday()) {
                    $days["{$year}-{$month}-03"] = $key;
                }
            }
        }
        ksort($days);

        return $days;
    }

    /** Easter Sunday of the Gregorian calendar (Meeus, Jones, Butcher); needs no PHP extension. */
    private static function easter(int $year): CarbonImmutable
    {
        $a = $year % 19;
        $b = intdiv($year, 100);
        $c = $year % 100;
        $h = (19 * $a + $b - intdiv($b, 4) - intdiv($b - intdiv($b + 8, 25) + 1, 3) + 15) % 30;
        $l = (32 + 2 * ($b % 4) + 2 * intdiv($c, 4) - $h - $c % 4) % 7;
        $m = intdiv($a + 11 * $h + 22 * $l, 451);
        $n = $h + $l - 7 * $m + 114;

        return CarbonImmutable::create($year, intdiv($n, 31), $n % 31 + 1, 0, 0, 0, 'UTC') ?? throw new \LogicException('No Easter.');
    }
}
