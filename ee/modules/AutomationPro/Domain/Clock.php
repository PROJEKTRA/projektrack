<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\AutomationPro\Domain;

use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Modules\Timesheets\Contracts\PublicHolidays;

/**
 * When a rule is due, in the time of the company (PRD-AUTO-04). Working days
 * are Monday to Friday without the public holidays of its region.
 */
final class Clock
{
    public const array EVERY = ['day', 'workday', 'week', 'month'];

    public const array UNITS = ['minutes', 'hours', 'days', 'workdays', 'morning'];

    /** Rules that wait for the next working day go on at this hour. */
    private const int MORNING = 8;

    private const int MAX_DAYS = 366;

    public function __construct(private readonly TenantContext $tenant, private readonly PublicHolidays $holidays) {}

    /** @param array<array-key, mixed> $on */
    public function next(array $on, CarbonImmutable $after): ?CarbonImmutable
    {
        $text = fn (string $key): string => is_scalar($on[$key] ?? null) ? (string) $on[$key] : '';
        if (preg_match('/^([01]\d|2[0-3]):([03]0)\z/', $text('time'), $m) !== 1) {
            return null;
        }
        $now = $after->setTimezone($this->tenant->current()->timezone);
        for ($i = 0; $i <= self::MAX_DAYS; $i++) {
            // Built from the date, so a change of the clock in between moves nothing.
            $day = $now->startOfDay()->addDays($i);
            $fits = match ($text('every')) {
                'day' => true,
                'workday' => $this->works($day),
                'week' => $day->dayOfWeekIso === (int) ($text('weekday') ?: 1),
                'month' => $day->day === min(max(1, (int) ($text('monthday') ?: 1)), $day->daysInMonth),
                default => false,
            };
            $due = $day->setTime((int) $m[1], (int) $m[2]);
            if ($fits && $due > $now) {
                return $due->utc();
            }
        }

        return null;
    }

    public function after(int $amount, string $unit): CarbonImmutable
    {
        $now = CarbonImmutable::now($this->tenant->current()->timezone);
        $amount = max(1, $amount);
        $until = match ($unit) {
            'minutes' => $now->addMinutes($amount),
            'hours' => $now->addHours($amount),
            'workdays' => $this->workdays($now, $amount),
            'morning' => $this->workdays($now, 1)->setTime(self::MORNING, 0),
            default => $now->addDays($amount),
        };
        $last = $now->addDays(self::MAX_DAYS);

        return ($until > $last ? $last : $until)->utc();
    }

    private function workdays(CarbonImmutable $day, int $amount): CarbonImmutable
    {
        for ($i = 0; $i < self::MAX_DAYS && $amount > 0; $i++) {
            $day = $day->addDay();
            $amount -= $this->works($day) ? 1 : 0;
        }

        return $day;
    }

    private function works(CarbonImmutable $day): bool
    {
        return $day->dayOfWeekIso <= 5 && ! $this->holidays->isHoliday(null, $day->toDateString());
    }
}
