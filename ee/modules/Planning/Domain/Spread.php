<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\Planning\Domain;

use App\I18n\Week;
use Carbon\CarbonImmutable;
use Modules\Timesheets\Contracts\CompanyDays;

/**
 * Puts planned hours on days (S-1926): the same minutes on each day, and those that do not divide on the first days.
 * Hours for each week are counted by the working days of the company, so the sum tells nothing about the person.
 *
 * Where a person has no day at all in the period the hours stand on the days that would be worked, never nowhere:
 * a refusal would tell of an absence.
 *
 * @phpstan-type Hours array<string, array{full: int, free: int, assumed: bool}>
 * @phpstan-type Weeks list<array{from: string, to: string, days: list<string>}>
 */
final readonly class Spread
{
    public function __construct(private CompanyDays $company) {}

    /**
     * @param  list<string>  $days
     * @return array<string, int> day => minutes, without days that get none; the sum is exact
     */
    public static function over(int $minutes, array $days): array
    {
        if ($days === []) {
            return [];
        }
        $each = intdiv($minutes, count($days));
        $rest = $minutes % count($days);
        $spread = [];
        foreach ($days as $i => $day) {
            if (($part = $each + ($i < $rest ? 1 : 0)) > 0) {
                $spread[$day] = $part;
            }
        }

        return $spread;
    }

    /**
     * Whole weeks of the company that touch the period, with the days it works, read once for many plans.
     *
     * @return Weeks
     */
    public function weeks(string $from, string $to): array
    {
        $weeks = $at = [];
        for ($week = Week::first(CarbonImmutable::parse($from, 'UTC')); $week->year < 10000 && $week->toDateString() <= $to; $week = $week->addWeek()) {
            foreach (self::dates($week->toDateString(), $week->addDays(6)->toDateString()) as $day) {
                $at[$day] = count($weeks);
            }
            $weeks[] = ['from' => $week->toDateString(), 'to' => $week->addDays(6)->toDateString(), 'days' => []];
        }
        foreach ($weeks === [] ? [] : $this->company->workingDays($weeks[0]['from'], $weeks[count($weeks) - 1]['to']) as $day) {
            if (isset($at[$day], $weeks[$at[$day]])) {
                $weeks[$at[$day]]['days'][] = $day;
            }
        }

        return $weeks;
    }

    /**
     * The same minutes over the working days of the company alone, whatever is known of the person: for who may not see
     * figures of the person, and for what nobody does any more. The sum is the one that was saved.
     *
     * @param  Weeks|null  $weeks
     * @return array<string, int>
     */
    public function evenly(Allocation $allocation, ?array $weeks = null): array
    {
        [$from, $to] = [$allocation->start_date->toDateString(), $allocation->end_date->toDateString()];
        $weeks ??= $this->weeks($from, $to);
        $shape = $allocation->minutes_per_week === null ? [] : $this->days($from, $to, 0, $allocation->minutes_per_week, null, $weeks);
        $whole = array_sum($shape);
        if ($whole === 0) {
            return $this->days($from, $to, $allocation->minutes, null, null, $weeks);
        }
        // The company may have closed on a day since it was saved: the shape is of today, the sum stays.
        $spread = [];
        $until = $given = 0;
        foreach ($shape as $day => $minutes) {
            $until += $minutes;
            $spread[$day] = intdiv($allocation->minutes * $until, $whole) - $given;
            $given += $spread[$day];
        }

        return $spread;
    }

    /**
     * @param  string  $from  first and last day (Y-m-d), both included
     * @param  Hours|null  $hours  of the person, as TeamHours::days() gives them; null spreads by the days of the company alone
     * @param  Weeks|null  $weeks  as weeks() gives them, for this period or a longer one; null reads them
     * @return array<string, int>
     */
    public function days(string $from, string $to, int $minutes, ?int $perWeek, ?array $hours, ?array $weeks = null): array
    {
        $weeks = array_filter($weeks ?? $this->weeks($from, $to), fn (array $week): bool => $week['to'] >= $from && $week['from'] <= $to);
        if ($perWeek === null) {
            return self::over($minutes, $this->on($from, $to, self::within(array_merge(...array_column($weeks, 'days')), $from, $to), $hours));
        }
        $spread = [];
        foreach ($weeks as $week) {
            $whole = $week['days'];
            $part = self::within($whole, $from, $to);
            // A week that is cut has its share of the hours, half a minute up; a week the company does not work has none.
            $share = $whole === [] ? 0 : intdiv(2 * $perWeek * count($part) + count($whole), 2 * count($whole));
            $spread += self::over($share, $this->on(max($week['from'], $from), min($week['to'], $to), $part, $hours));
        }

        return $spread;
    }

    /**
     * @param  list<string>  $days
     * @return list<string>
     */
    private static function within(array $days, string $from, string $to): array
    {
        return array_values(array_filter($days, fn (string $day): bool => $day >= $from && $day <= $to));
    }

    /**
     * @param  list<string>  $company
     * @param  Hours|null  $hours
     * @return list<string> the days the person is there, else those the person would work, else those of the company, else all
     */
    private function on(string $from, string $to, array $company, ?array $hours): array
    {
        $own = array_filter($hours ?? [], fn (string $day): bool => $day >= $from && $day <= $to, ARRAY_FILTER_USE_KEY);
        $free = array_keys(array_filter($own, fn (array $day): bool => $day['free'] > 0));
        foreach ([$free, array_keys($own), $company] as $days) {
            if ($days !== []) {
                return $days;
            }
        }

        return self::dates($from, $to);
    }

    /** @return list<string> */
    public static function dates(string $from, string $to): array
    {
        $dates = [];
        for ($day = CarbonImmutable::parse($from, 'UTC'); $day->year < 10000 && $day->toDateString() <= $to; $day = $day->addDay()) {
            $dates[] = $day->toDateString();
        }

        return $dates;
    }
}
