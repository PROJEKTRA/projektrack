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
    public const array REGIONS = ['none', 'ba_fbih', 'ba_rs', 'de_bw', 'de_by', 'de_by_catholic', 'de_by_augsburg', 'de_be', 'de_bb', 'de_hb', 'de_hh', 'de_he', 'de_mv', 'de_ni', 'de_nw', 'de_rp', 'de_sl', 'de_sn', 'de_sn_catholic', 'de_st', 'de_sh', 'de_th', 'de_th_catholic', 'us', 'us_ca', 'us_fl', 'us_il', 'us_ma', 'us_nj', 'us_ny', 'us_pa', 'us_tx', 'us_wa'];

    /** Same day every year. */
    private const array FIXED = [
        'ba_fbih' => ['01-01' => 'new_year', '01-02' => 'new_year', '03-01' => 'independence', '05-01' => 'labour', '05-02' => 'labour', '11-25' => 'statehood'],
        'ba_rs' => ['01-01' => 'new_year', '01-02' => 'new_year', '01-09' => 'republic_day', '05-01' => 'labour', '05-02' => 'labour', '05-09' => 'victory_day', '11-21' => 'peace_agreement'],
    ];

    /** Holidays of every German state: days of the year, and days after Easter Sunday. */
    private const array DE_FIXED = ['01-01' => 'new_year', '05-01' => 'labour', '10-03' => 'unity', '12-25' => 'christmas', '12-26' => 'christmas_second'];

    private const array DE_EASTER = [-2 => 'good_friday', 1 => 'easter_monday', 39 => 'ascension', 50 => 'whit_monday'];

    /**
     * What a state adds, as the law stands in 2026: a day of the year, or days after Easter.
     * What only some of its places have is a region of its own (S-1856): the Catholic places of Bavaria, Augsburg among
     * them, and those of Saxony and Thuringia. Which places those are is not kept here; a person chooses.
     */
    private const array DE_STATES = [
        'de_bb' => [0 => 'easter_sunday', 49 => 'whit_sunday', '10-31' => 'reformation'],
        'de_be' => ['03-08' => 'womens_day'],
        'de_bw' => ['01-06' => 'epiphany', 60 => 'corpus_christi', '11-01' => 'all_saints'],
        'de_by' => ['01-06' => 'epiphany', 60 => 'corpus_christi', '11-01' => 'all_saints'],
        'de_by_catholic' => ['01-06' => 'epiphany', 60 => 'corpus_christi', '08-15' => 'assumption', '11-01' => 'all_saints'],
        'de_by_augsburg' => ['01-06' => 'epiphany', 60 => 'corpus_christi', '08-08' => 'peace_festival', '08-15' => 'assumption', '11-01' => 'all_saints'],
        'de_hb' => ['10-31' => 'reformation'],
        'de_he' => [60 => 'corpus_christi'],
        'de_hh' => ['10-31' => 'reformation'],
        'de_mv' => ['03-08' => 'womens_day', '10-31' => 'reformation'],
        'de_ni' => ['10-31' => 'reformation'],
        'de_nw' => [60 => 'corpus_christi', '11-01' => 'all_saints'],
        'de_rp' => [60 => 'corpus_christi', '11-01' => 'all_saints'],
        'de_sh' => ['10-31' => 'reformation'],
        'de_sl' => [60 => 'corpus_christi', '08-15' => 'assumption', '11-01' => 'all_saints'],
        // The day of repentance is computed in germany().
        'de_sn' => ['10-31' => 'reformation'],
        'de_sn_catholic' => [60 => 'corpus_christi', '10-31' => 'reformation'],
        'de_st' => ['01-06' => 'epiphany', '10-31' => 'reformation'],
        'de_th' => ['09-20' => 'childrens_day', '10-31' => 'reformation'],
        'de_th_catholic' => [60 => 'corpus_christi', '09-20' => 'childrens_day', '10-31' => 'reformation'],
    ];

    /** Holidays a state gave once. */
    private const array ONCE = ['de_be' => ['2025-05-08', '2028-06-17']];

    /**
     * Holidays of the United States: a day of the year, or the nth weekday of a
     * month (-1 the last), 0 being Sunday.
     */
    private const array US = [
        'new_year' => '01-01', 'mlk' => [1, 1, 3], 'presidents' => [2, 1, 3], 'memorial' => [5, 1, -1], 'juneteenth' => '06-19', 'independence_us' => '07-04',
        'labor' => [9, 1, 1], 'columbus' => [10, 1, 2], 'veterans' => '11-11', 'thanksgiving' => [11, 4, 4], 'christmas' => '12-25',
    ];

    /** The Friday after Thanksgiving, and the Tuesday after the first Monday of November. */
    private const array AFTER_THANKSGIVING = [11, 4, 4, 1];

    private const array ELECTION = [11, 1, 1, 1];

    /**
     * What a state adds to the holidays of the United States or has on another day, what it leaves out, and what it
     * does with a day of the year on a weekend: "both" gives the Friday before a Saturday and the Monday after a
     * Sunday, "sunday" only the Monday, "never" nothing. The days are those on which the offices of the state close
     * (S-1860); no law makes a private employer give them. A number is a day after Easter, a fourth number in a list
     * the days after the weekday.
     */
    private const array US_STATES = [
        // From 2027 the day of the farmworkers is 10 April.
        'us_ca' => [['cesar_chavez' => '03-31', 'farmworkers' => '04-10', 'after_thanksgiving' => self::AFTER_THANKSGIVING], ['juneteenth', 'columbus'], 'sunday'],
        'us_fl' => [['after_thanksgiving' => self::AFTER_THANKSGIVING], ['presidents', 'juneteenth', 'columbus'], 'both'],
        // Election day only in even years.
        'us_il' => [['lincoln' => '02-12', 'election' => self::ELECTION, 'after_thanksgiving' => self::AFTER_THANKSGIVING], [], 'both'],
        'us_ma' => [['patriots' => [4, 1, 3]], [], 'sunday'],
        'us_nj' => [['good_friday' => -2, 'juneteenth' => [6, 5, 3], 'election' => self::ELECTION], [], 'both'],
        'us_ny' => [['lincoln' => '02-12', 'election' => self::ELECTION], [], 'sunday'],
        'us_pa' => [['after_thanksgiving' => self::AFTER_THANKSGIVING], [], 'both'],
        // On 19 June the offices stay open with fewer people.
        'us_tx' => [['after_thanksgiving' => self::AFTER_THANKSGIVING, 'christmas_eve' => '12-24', 'day_after_christmas' => '12-26'], ['juneteenth', 'columbus'], 'never'],
        'us_wa' => [['after_thanksgiving' => self::AFTER_THANKSGIVING], ['columbus'], 'both'],
    ];

    /** Rules that count only in some years: from, to, and only in even ones. */
    private const array US_YEARS = [
        'us_ca' => ['cesar_chavez' => [0, 2026, false], 'farmworkers' => [2027, 9999, false]],
        'us_il' => ['election' => [0, 9999, true]],
    ];

    /** @return array<string, string> date => key of absences:holiday.* */
    public static function of(string $region, int $year): array
    {
        if (str_starts_with($region, 'us')) {
            return self::unitedStates($region, $year);
        }
        if (isset(self::DE_STATES[$region])) {
            return self::germany($region, $year);
        }
        $days = [];
        foreach (self::FIXED[$region] ?? [] as $day => $key) {
            $days["{$year}-{$day}"] = $key;
        }
        if ($region === 'ba_fbih' || $region === 'ba_rs') {
            // In the Federation a Sunday among the two days of New Year or of Labour Day makes the day after them a holiday,
            // in Republika Srpska only a Sunday on the second day; other Sundays are not moved by law, and what the government
            // decides is entered as a company day. Days of the churches are not in the table either: they are company days.
            foreach (['01' => 'new_year', '05' => 'labour'] as $month => $key) {
                if (CarbonImmutable::parse("{$year}-{$month}-02", 'UTC')->isSunday() || ($region === 'ba_fbih' && CarbonImmutable::parse("{$year}-{$month}-01", 'UTC')->isSunday())) {
                    $days["{$year}-{$month}-03"] = $key;
                }
            }
        }
        ksort($days);

        return $days;
    }

    /** @return array<string, string> */
    private static function germany(string $region, int $year): array
    {
        $days = [];
        $easter = self::easter($year);
        // Not array_merge or a spread: both renumber the days after Easter.
        foreach ([self::DE_FIXED, self::DE_EASTER, self::DE_STATES[$region]] as $rules) {
            foreach ($rules as $rule => $key) {
                $days[is_int($rule) ? $easter->addDays($rule)->toDateString() : "{$year}-{$rule}"] = $key;
            }
        }
        if (str_starts_with($region, 'de_sn')) {
            // The Wednesday before 23 November.
            $days[CarbonImmutable::parse("{$year}-11-23", 'UTC')->previous(CarbonImmutable::WEDNESDAY)->toDateString()] = 'repentance';
        }
        foreach (self::ONCE[$region] ?? [] as $date) {
            if (str_starts_with($date, "{$year}-")) {
                $days[$date] = 'one_off';
            }
        }
        ksort($days);

        return $days;
    }

    /**
     * Federal employers observe a holiday on a Sunday on Monday and one on a Saturday on Friday; a state as its rule
     * says, and in California the Friday is only for Veterans Day.
     *
     * @return array<string, string>
     */
    private static function unitedStates(string $region, int $year): array
    {
        [$more, $without, $weekend] = self::US_STATES[$region] ?? [[], [], 'both'];
        $rules = array_diff_key([...self::US, ...$more], array_flip($without));
        $days = [];
        // New Year of the next year may be observed on 31 December.
        foreach ([$year, $year + 1] as $y) {
            foreach ($rules as $key => $rule) {
                [$from, $to, $even] = self::US_YEARS[$region][$key] ?? [0, 9999, false];
                if ($y < $from || $y > $to || ($even && $y % 2 !== 0)) {
                    continue;
                }
                $date = match (true) {
                    is_string($rule) => CarbonImmutable::parse("{$y}-{$rule}", 'UTC'),
                    is_int($rule) => self::easter($y)->addDays($rule),
                    default => self::nth($y, $rule[0], $rule[1], $rule[2])->addDays($rule[3] ?? 0),
                };
                $days[$date->toDateString()] = $key;
                if (is_string($rule) && $date->isSunday() && $weekend !== 'never') {
                    $days[$date->addDay()->toDateString()] ??= $key;
                } elseif (is_string($rule) && $date->isSaturday() && ($weekend === 'both' || ($region === 'us_ca' && $key === 'veterans'))) {
                    $days[$date->subDay()->toDateString()] ??= $key;
                }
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
