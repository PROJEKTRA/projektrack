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
    public const array REGIONS = ['none', 'ba_fbih', 'de_bw', 'us', 'us_ca', 'us_ma', 'us_ny'];

    /** Same day every year. */
    private const array FIXED = [
        'ba_fbih' => ['01-01' => 'new_year', '01-02' => 'new_year', '03-01' => 'independence', '05-01' => 'labour', '05-02' => 'labour', '11-25' => 'statehood'],
        'de_bw' => ['01-01' => 'new_year', '01-06' => 'epiphany', '05-01' => 'labour', '10-03' => 'unity', '11-01' => 'all_saints', '12-25' => 'christmas', '12-26' => 'christmas_second'],
    ];

    /** Days after Easter Sunday. */
    private const array EASTER = [
        'de_bw' => [-2 => 'good_friday', 1 => 'easter_monday', 39 => 'ascension', 50 => 'whit_monday', 60 => 'corpus_christi'],
    ];

    /**
     * Holidays of the United States: a day of the year, or the nth weekday of a
     * month (-1 the last), 0 being Sunday.
     */
    private const array US = [
        'new_year' => '01-01', 'mlk' => [1, 1, 3], 'presidents' => [2, 1, 3], 'memorial' => [5, 1, -1], 'juneteenth' => '06-19', 'independence_us' => '07-04',
        'labor' => [9, 1, 1], 'columbus' => [10, 1, 2], 'veterans' => '11-11', 'thanksgiving' => [11, 4, 4], 'christmas' => '12-25',
    ];

    /** What a state adds to the holidays of the United States (null) or leaves out. */
    private const array US_STATES = [
        'us_ca' => [['cesar_chavez' => '03-31'], ['juneteenth', 'columbus']],
        'us_ma' => [['patriots' => [4, 1, 3]], []],
        'us_ny' => [['lincoln' => '02-12'], []],
    ];

    /** @return array<string, string> date => key of absences:holiday.* */
    public static function of(string $region, int $year): array
    {
        if (str_starts_with($region, 'us')) {
            return self::unitedStates($region, $year);
        }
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

    /**
     * A holiday on a Sunday is observed on Monday, for federal employers also
     * one on a Saturday on Friday; in California that is so for Veterans Day only.
     *
     * @return array<string, string>
     */
    private static function unitedStates(string $region, int $year): array
    {
        [$more, $without] = self::US_STATES[$region] ?? [[], []];
        $rules = array_diff_key([...self::US, ...$more], array_flip($without));
        $days = [];
        // New Year of the next year may be observed on 31 December.
        foreach ([$year, $year + 1] as $y) {
            foreach ($rules as $key => $rule) {
                $date = is_string($rule) ? CarbonImmutable::parse("{$y}-{$rule}", 'UTC') : self::nth($y, ...$rule);
                $days[$date->toDateString()] = $key;
                if (is_string($rule) && $date->isSunday()) {
                    $days[$date->addDay()->toDateString()] ??= $key;
                } elseif (is_string($rule) && $date->isSaturday() && ($region === 'us' || ($region === 'us_ca' && $key === 'veterans'))) {
                    $days[$date->subDay()->toDateString()] ??= $key;
                }
            }
            $thanksgiving = self::nth($y, 11, 4, 4);
            if ($region === 'us_ca') {
                $days[$thanksgiving->addDay()->toDateString()] = 'after_thanksgiving';
            }
            if ($region === 'us_ny') {
                // Tuesday after the first Monday of November.
                $days[self::nth($y, 11, 1, 1)->addDay()->toDateString()] = 'election';
            }
        }
        $days = array_filter($days, fn (string $date): bool => str_starts_with($date, "{$year}-"), ARRAY_FILTER_USE_KEY);
        ksort($days);

        return $days;
    }

    /** @param int $nth -1 for the last one */
    private static function nth(int $year, int $month, int $weekday, int $nth): CarbonImmutable
    {
        $first = CarbonImmutable::parse(sprintf('%d-%02d-01', $year, $month), 'UTC');
        $day = $first->addDays(($weekday - $first->dayOfWeek + 7) % 7)->addWeeks(max($nth, 1) - 1);
        while ($nth === -1 && $day->addWeek()->month === $month) {
            $day = $day->addWeek();
        }

        return $day;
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
