<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Absences\Domain;

use App\Models\User;
use App\Settings\Settings;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Which days a person works: the days of the own working time, else of the usual
 * week of the company, else Monday to Friday, without the public holidays of the person's region and company days.
 */
final class WorkCalendar
{
    /** The longest absence that can be asked for, in days. */
    public const int LONGEST = 366;

    public function __construct(private readonly Settings $settings, private readonly TenantContext $tenant) {}

    /**
     * Days off of each person, by the holidays that count for them on the day: their own, else those of the company.
     *
     * @param  list<string>  $userIds
     * @return array<string, array<string, string>> person => date => name in the current language
     */
    public function off(array $userIds, string $from, string $to): array
    {
        $own = UserRegion::query()->whereIn('user_id', $userIds)->get()->mapWithKeys(fn (UserRegion $r): array => [$r->user_id => $r->region])->all();
        $changes = $this->changes($userIds);
        $company = self::spans($changes[''] ?? [], $this->region(), $from, $to);
        $known = $off = [];
        foreach ($userIds as $id) {
            $off[$id] = [];
            foreach (self::spans($changes[$id] ?? [], $own[$id] ?? null, $from, $to) as [$region, $first, $last]) {
                foreach ($region === null ? $company : [[$region, $first, $last]] as [$counts, $start, $end]) {
                    [$start, $end] = [max($start, $first), min($end, $last)];
                    if ($start <= $end) {
                        $off[$id] += $known["{$counts} {$start} {$end}"] ??= $this->daysOff($counts ?? 'none', $start, $end);
                    }
                }
            }
        }

        return $off;
    }

    /** Whose public holidays count on a day, for a person or for the company. */
    public function regionOn(?string $userId, string $date): string
    {
        $changes = $this->changes($userId === null ? [] : [$userId]);
        $own = $userId === null ? null : self::spans($changes[$userId] ?? [], UserRegion::query()->where('user_id', $userId)->first()?->region, $date, $date)[0][0];

        return $own ?? self::spans($changes[''] ?? [], $this->region(), $date, $date)[0][0] ?? 'none';
    }

    /** @return list<string> public holidays of the company, each by the region that counted on the day */
    public function companyHolidays(string $from, string $to): array
    {
        $days = [];
        foreach (self::spans($this->changes([])[''] ?? [], $this->region(), $from, $to) as [$region, $first, $last]) {
            for ($year = (int) substr($first, 0, 4); $year <= (int) substr($last, 0, 4); $year++) {
                $days = [...$days, ...array_filter(array_keys(Holidays::of($region ?? 'none', $year)), fn (string $day): bool => $day >= $first && $day <= $last)];
            }
        }

        return $days;
    }

    /**
     * @param  list<string>  $userIds
     * @return array<string, list<RegionChange>> by person, those of the company under an empty key; oldest first
     */
    private function changes(array $userIds): array
    {
        $changes = [];
        foreach (RegionChange::query()->where(fn ($q) => $q->whereNull('user_id')->orWhereIn('user_id', $userIds))->orderBy('valid_from')->get() as $change) {
            $changes[$change->user_id ?? ''][] = $change;
        }

        return $changes;
    }

    /**
     * What counted when, inside a period.
     *
     * @param  list<RegionChange>  $changes  oldest first
     * @return non-empty-list<array{0: string|null, 1: string, 2: string}> region, first and last day
     */
    private static function spans(array $changes, ?string $now, string $from, string $to): array
    {
        $spans = [];
        foreach ($changes as $change) {
            $day = $change->valid_from->toDateString();
            if ($day > $from && $day <= $to) {
                $spans[] = [$change->region_before, $from, CarbonImmutable::parse($day, 'UTC')->subDay()->toDateString()];
                $from = $day;
            } elseif ($day > $to) {
                $now = $change->region_before;
                break;
            }
        }
        $spans[] = [$now, $from, $to];

        return $spans;
    }

    /**
     * The working times of a person, oldest first: the usual week of the company from the day the person
     * is here, until the first own working time.
     *
     * @return list<WorkingTime>
     */
    public function times(string $userId): array
    {
        return $this->timesOf([$userId])[$userId];
    }

    /**
     * The same for many people, read once.
     *
     * @param  list<string>  $userIds
     * @return array<string, list<WorkingTime>>
     */
    public function timesOf(array $userIds): array
    {
        $all = [];
        foreach (WorkingTime::query()->whereIn('user_id', $userIds)->orderBy('valid_from')->get() as $time) {
            $all[$time->user_id][] = $time;
        }
        $weeks = UsualWeek::query()->orderBy('valid_from')->get();
        $created = $weeks->isEmpty() ? collect() : User::query()->whereIn('id', $userIds)->pluck('created_at', 'id');
        $result = [];
        foreach ($userIds as $id) {
            $own = $all[$id] ?? [];
            $first = $own === [] ? '9999-12-31' : $own[0]->valid_from->toDateString();
            $here = $created->get($id) instanceof CarbonInterface ? $this->dayOf($created->get($id)) : '';
            $times = [];
            foreach ($weeks as $week) {
                $from = max($here, $week->valid_from->toDateString());
                if ($from < $first && $week->valid_from->toDateString() < $first) {
                    // Of the weeks before the person came only the last one is left.
                    $times[$from] = new WorkingTime(['user_id' => $id, 'valid_from' => $from, 'minutes' => $week->minutes]);
                }
            }
            $result[$id] = [...array_values($times), ...$own];
        }

        return $result;
    }

    /** The region of the company as it is set now. */
    public function region(): string
    {
        // As it is kept, so it is also known while the module is switched off (S-1942).
        $company = $this->settings->kept('absences.region');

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
        $off = $this->off([$userId], $from, $to)[$userId];
        $times = $this->times($userId);
        $works = function (string $date) use ($times): bool {
            $minutes = WorkingTime::minutesOn($times, $date);

            return $minutes === null ? ! self::isWeekend($date) : $minutes > 0;
        };

        return array_values(array_filter(self::dates($from, $to), fn (string $date): bool => $works($date) && ! isset($off[$date])));
    }

    /** @return list<string> the days the company works: by its holidays, its own days off and its usual week */
    public function companyDays(string $from, string $to): array
    {
        $off = [];
        foreach (self::spans($this->changes([])[''] ?? [], $this->region(), $from, $to) as [$region, $first, $last]) {
            $off += $this->daysOff($region ?? 'none', $first, $last);
        }
        $weeks = array_values(UsualWeek::query()->orderBy('valid_from')->get()->map(fn (UsualWeek $week): WorkingTime => new WorkingTime(['valid_from' => $week->valid_from, 'minutes' => $week->minutes]))->all());

        return array_values(array_filter(self::dates($from, $to), function (string $date) use ($weeks, $off): bool {
            $minutes = WorkingTime::minutesOn($weeks, $date);

            return ! isset($off[$date]) && ($minutes === null ? ! self::isWeekend($date) : $minutes > 0);
        }));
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

    public static function isWeekend(string $date): bool
    {
        return CarbonImmutable::parse($date, 'UTC')->isWeekend();
    }

    /** Minutes that really pass between two times of a day where the company is, also when the clock changes. */
    public function minutesBetween(string $date, string $from, string $to): int
    {
        $zone = $this->tenant->current()->timezone;

        return intdiv(CarbonImmutable::parse("{$date} {$to}", $zone)->getTimestamp() - CarbonImmutable::parse("{$date} {$from}", $zone)->getTimestamp(), 60);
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
