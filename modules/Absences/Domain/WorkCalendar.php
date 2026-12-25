<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Absences\Domain;

use App\Settings\Settings;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Which days a person works: the days of the own working time, else Monday to
 * Friday, without the public holidays of the person's region and company days.
 */
final class WorkCalendar
{
    /** The longest absence that can be asked for, in days. */
    public const int LONGEST = 366;

    public function __construct(private readonly Settings $settings, private readonly TenantContext $tenant) {}

    /**
     * Region of each person; the company's where none is set.
     *
     * @param  list<string>  $userIds
     * @return array<string, string>
     */
    public function regions(array $userIds): array
    {
        $own = UserRegion::query()->whereIn('user_id', $userIds)->get()->mapWithKeys(fn (UserRegion $r): array => [$r->user_id => $r->region])->all();

        return [...array_fill_keys($userIds, $this->region()), ...$own];
    }

    /** The region of the company. */
    public function region(): string
    {
        $company = $this->settings->get('absences.region');

        return is_string($company) ? $company : 'none';
    }

    /**
     * Days off for everybody of the region: date => name in the current language.
     *
     * @return array<string, string>
     */
    public function daysOff(string $region, string $from, string $to): array
    {
        $days = [];
        for ($year = (int) substr($from, 0, 4); $year <= (int) substr($to, 0, 4); $year++) {
            foreach (Holidays::of($region, $year) as $date => $key) {
                $days[$date] = (string) __('absences:holiday.'.$key);
            }
        }
        foreach (CompanyDay::query()->whereDate('day', '>=', $from)->whereDate('day', '<=', $to)->get() as $day) {
            $days[$day->day->toDateString()] ??= $day->name;
        }

        return array_filter($days, fn (string $date): bool => $date >= $from && $date <= $to, ARRAY_FILTER_USE_KEY);
    }

    /** @return list<string> */
    public function workingDays(string $userId, string $from, string $to): array
    {
        $off = $this->daysOff($this->regions([$userId])[$userId], $from, $to);
        $times = WorkingTime::of($userId);
        $works = function (string $date) use ($times): bool {
            $minutes = WorkingTime::minutesOn($times, $date);

            return $minutes === null ? ! self::isWeekend($date) : $minutes > 0;
        };

        return array_values(array_filter(self::dates($from, $to), fn (string $date): bool => $works($date) && ! isset($off[$date])));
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

    public static function isWeekend(string $date): bool
    {
        return CarbonImmutable::parse($date, 'UTC')->isWeekend();
    }

    /** Today where the company is. */
    public function today(): string
    {
        return $this->dayOf(now());
    }

    /** The day a moment falls on for the company. */
    public function dayOf(CarbonInterface $moment): string
    {
        return CarbonImmutable::instance($moment)->setTimezone($this->tenant->current()->timezone)->toDateString();
    }
}
