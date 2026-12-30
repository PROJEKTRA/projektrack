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
     * @param  string  $from  first and last day (Y-m-d), both included
     * @param  Hours|null  $hours  of the person, as TeamHours::days() gives them; null spreads by the days of the company alone
     * @return array<string, int>
     */
    public function days(string $from, string $to, int $minutes, ?int $perWeek, ?array $hours): array
    {
        if ($perWeek === null) {
            return self::over($minutes, $this->on($from, $to, $this->company->workingDays($from, $to), $hours));
        }
        $spread = [];
        for ($week = Week::first(CarbonImmutable::parse($from, 'UTC')); $week->toDateString() <= $to; $week = $week->addWeek()) {
            [$first, $last] = [$week->toDateString(), $week->addDays(6)->toDateString()];
            $whole = $this->company->workingDays($first, $last);
            [$first, $last] = [max($first, $from), min($last, $to)];
            $part = array_values(array_filter($whole, fn (string $day): bool => $day >= $first && $day <= $last));
            // A week that is cut has its share of the hours, half a minute up; a week the company does not work has none.
            $share = $whole === [] ? 0 : intdiv(2 * $perWeek * count($part) + count($whole), 2 * count($whole));
            $spread += self::over($share, $this->on($first, $last, $part, $hours));
        }

        return $spread;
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
        for ($day = CarbonImmutable::parse($from, 'UTC'); $day->toDateString() <= $to; $day = $day->addDay()) {
            $dates[] = $day->toDateString();
        }

        return $dates;
    }
}
