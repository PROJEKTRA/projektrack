<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\ServiceDesk\Domain;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Closure;

/**
 * Counts time of service (S-1899), here and nowhere else: whole minutes that have really passed inside the hours of
 * service. The hours are read by the local clock, the minutes between instants, so a night in which the clock changes
 * is an hour shorter or longer.
 */
final class ServiceTime
{
    /** How far ahead a target is looked for, in days. */
    private const int AHEAD = 1100;

    /** @var array<int, array<string, true>> days off by year */
    private array $off = [];

    /**
     * @param  array<int, list<array{0: int, 1: int}>>  $week  by day, 1 for Monday to 7: from and to as minutes of the day, to 1440 at most, in order and apart
     * @param  array<string, list<array{0: int, 1: int}>>  $special  the same for one date, instead of its day of the week and of any holiday; empty for a day off
     * @param  Closure(string, string): list<string>  $holidays  days off between two dates
     */
    public function __construct(private readonly string $zone, private readonly array $week, private readonly array $special, private readonly Closure $holidays) {}

    /** When so many minutes of service have passed; null when there never are as many. */
    public function due(CarbonInterface $from, int $minutes): ?CarbonImmutable
    {
        $from = self::whole($from);
        if ($minutes <= 0) {
            return $from;
        }
        $day = $from->setTimezone($this->zone)->toDateString();
        for ($days = 0; $days < self::AHEAD; $days++) {
            foreach ($this->spans($day) as [$start, $end]) {
                $start = $start->max($from);
                $here = self::between($start, $end);
                if ($here >= $minutes) {
                    return $start->addMinutes($minutes);
                }
                $minutes -= $here;
            }
            $day = self::next($day);
        }

        return null;
    }

    /** The same time of day so many days of service later; null when there never are as many. */
    public function days(CarbonInterface $from, int $days): ?CarbonImmutable
    {
        $local = self::whole($from)->setTimezone($this->zone);
        $day = $local->toDateString();
        for ($ahead = 0; $ahead < self::AHEAD && $days > 0; $ahead++) {
            $day = self::next($day);
            $days -= $this->spans($day) === [] ? 0 : 1;
        }

        return $days > 0 ? null : $this->instant(CarbonImmutable::parse($day, 'UTC'), $local->hour * 60 + $local->minute);
    }

    /** The first minute of service from an instant on, which can be this one; null when there is none. */
    public function open(CarbonInterface $at): ?CarbonImmutable
    {
        return $this->due($at, 1)?->subMinute();
    }

    /** Minutes of service between two instants. */
    public function minutes(CarbonInterface $from, CarbonInterface $to): int
    {
        [$from, $to] = [self::whole($from), self::whole($to)];
        $last = $to->setTimezone($this->zone)->toDateString();
        $minutes = 0;
        for ($day = $from->setTimezone($this->zone)->toDateString(); $day <= $last; $day = self::next($day)) {
            foreach ($this->spans($day) as [$start, $end]) {
                $minutes += self::between($start->max($from), $end->min($to));
            }
        }

        return $minutes;
    }

    /** Targets and what is used of them are whole minutes, so the seconds of an instant do not count. */
    public static function whole(CarbonInterface $at): CarbonImmutable
    {
        return CarbonImmutable::instance($at)->utc()->startOfMinute();
    }

    /** @return list<array{0: CarbonImmutable, 1: CarbonImmutable}> the hours of a date as instants */
    private function spans(string $date): array
    {
        $local = CarbonImmutable::parse($date, 'UTC');
        $hours = $this->special[$date] ?? (isset($this->daysOff($local->year)[$date]) ? [] : $this->week[$local->dayOfWeekIso] ?? []);

        $spans = [];
        $last = null;
        foreach ($hours as [$from, $to]) {
            [$start, $end] = [$this->instant($local, $from), $this->instant($local, $to)];
            // In an hour the clock skips, a span can seem to begin before the last one has ended.
            $start = $last === null ? $start : $start->max($last);
            $spans[] = [$start, $end];
            $last = $end;
        }

        return $spans;
    }

    private function instant(CarbonImmutable $day, int $minute): CarbonImmutable
    {
        // By the clock on the wall: 1440 is midnight of the next day.
        return CarbonImmutable::parse($day->addMinutes($minute)->format('Y-m-d H:i'), $this->zone)->utc();
    }

    /** @return array<string, true> */
    private function daysOff(int $year): array
    {
        return $this->off[$year] ??= array_fill_keys(($this->holidays)("{$year}-01-01", "{$year}-12-31"), true);
    }

    private static function between(CarbonImmutable $from, CarbonImmutable $to): int
    {
        return max(0, intdiv($to->getTimestamp() - $from->getTimestamp(), 60));
    }

    private static function next(string $date): string
    {
        return CarbonImmutable::parse($date, 'UTC')->addDay()->toDateString();
    }
}
