<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Absences\Domain;

use Illuminate\Support\Collection;

/**
 * A day in small whole parts, so that hours of days of different length add up (S-1854). The parts are fine enough
 * for all hours of a year to come back to the minute.
 */
final class DayParts
{
    public const int HALF = 25_200;

    private const int DAY = 2 * self::HALF;

    /** Hours when nothing is known about the working time. */
    private const int USUAL = 480;

    public static function ofMinutes(int $minutes, int $dayMinutes): int
    {
        return intdiv(2 * $minutes * self::DAY + $dayMinutes, 2 * $dayMinutes);
    }

    /** @return array{0: int, 1: int} whole half days, and the minutes beside them on a day of this length; both below zero when the parts are */
    public static function split(int $parts, int $dayMinutes): array
    {
        $rest = abs($parts) % self::HALF;
        $minutes = intdiv(2 * $rest * $dayMinutes + self::DAY, 2 * self::DAY);
        $halves = intdiv(abs($parts), self::HALF);
        // The rest rounds to half a day: then it is one.
        if (2 * $minutes >= $dayMinutes) {
            [$halves, $minutes] = [$halves + 1, 0];
        }

        return $parts < 0 ? [-$halves, -$minutes] : [$halves, $minutes];
    }

    /** @param iterable<AbsenceDay> $days */
    public static function sum(iterable $days): int
    {
        $parts = 0;
        foreach ($days as $day) {
            $parts += $day->halves * self::HALF + ($day->minutes === null ? 0 : self::ofMinutes($day->minutes, $day->day_minutes ?? self::USUAL));
        }

        return $parts;
    }

    /**
     * What one day of vacation is for a person on a date: the average of the days they work.
     *
     * @param  list<WorkingTime>  $times  oldest first
     */
    public static function length(array $times, string $date): int
    {
        $first = $times === [] ? $date : max($date, $times[0]->valid_from->toDateString());
        $week = [];
        foreach ($times as $time) {
            $week = $time->valid_from->toDateString() <= $first ? array_filter($time->minutes) : $week;
        }

        return $week === [] ? self::USUAL : intdiv(2 * array_sum($week) + count($week), 2 * count($week));
    }

    /**
     * Minutes of a day a person need not work because of its absences, never more than there are.
     *
     * @param  iterable<AbsenceDay>|null  $days  of one date
     */
    public static function minutesOff(?iterable $days, int $target): int
    {
        // A loop: a year of 200 people asks this for each of their days.
        $halves = $minutes = 0;
        foreach ($days ?? [] as $day) {
            $halves += $day->halves;
            $minutes += $day->minutes ?? 0;
        }

        return min($target, intdiv($target * min(2, $halves), 2) + $minutes);
    }

    /**
     * Whether absences of one date fill more than the day, or with $whole at least the whole day.
     *
     * @param  Collection<int, AbsenceDay>  $days
     */
    public static function fills(Collection $days, bool $whole = false): bool
    {
        $length = $days->max(fn (AbsenceDay $d): int => $d->day_minutes ?? 0);
        $length = is_int($length) && $length > 0 ? $length : 2;
        $sum = array_sum($days->map(fn (AbsenceDay $d): int => $d->halves * $length + 2 * ($d->minutes ?? 0))->all());

        return $whole ? $sum >= 2 * $length : $sum > 2 * $length;
    }
}
