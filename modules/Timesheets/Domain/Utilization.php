<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Timesheets\Domain;

use App\Tenancy\TenantContext;
use Brick\Math\BigRational;
use Brick\Math\RoundingMode;
use Modules\Timesheets\Contracts\TeamHours;

/**
 * How much of the available time was booked, and how much of it went to customers (S-1919). Hours count as worked,
 * not as billed: rounding for the customer makes nobody busier.
 *
 * @phpstan-type Share array{available_minutes: int|null, assumed: bool, booked_minutes: int, customer_minutes: int, customer_open_minutes: int, open_minutes: int, booked_percent: int|null, utilization_percent: int|null}
 */
final readonly class Utilization
{
    public function __construct(private TeamHours $hours, private TenantContext $tenant) {}

    /**
     * @param  list<string>  $userIds
     * @param  string  $from  first and last day (Y-m-d), both included
     * @return array<string, Share> by person; "available_minutes" is null when nobody keeps absences, "open_minutes" is the part of the booked ones not approved yet
     */
    public function of(array $userIds, string $from, string $to): array
    {
        return $this->over($userIds, [[$from, $to]])[0] ?? [];
    }

    /**
     * The same for several periods, with the calendar of all of them read once.
     *
     * @param  list<string>  $userIds
     * @param  non-empty-list<array{0: string, 1: string}>  $periods  first and last days, in their order
     * @return list<array<string, Share>>
     */
    public function over(array $userIds, array $periods): array
    {
        // Of a period that still runs only the days up to today: the hours to come would make every share small.
        $today = now($this->tenant->current()->timezone)->toDateString();
        $periods = array_map(fn (array $period): array => [$period[0], $period[0] <= $today ? min($period[1], $today) : $period[1]], $periods);
        $available = $this->hours->days($userIds, $periods[0][0], $periods[count($periods) - 1][1]);

        return array_map(function (array $period) use ($userIds, $available): array {
            $days = $available === null ? null : array_map(fn (array $days): array => array_filter($days, fn (string $day): bool => $day >= $period[0] && $day <= $period[1], ARRAY_FILTER_USE_KEY), $available);

            return $this->shares($userIds, $period[0], $period[1], $days);
        }, $periods);
    }

    /**
     * @param  list<string>  $userIds
     * @param  array<string, array<string, array{full: int, free: int, assumed: bool}>>|null  $available
     * @return array<string, Share>
     */
    private function shares(array $userIds, string $from, string $to, ?array $available): array
    {
        $booked = [];
        // Whether time is for a customer is frozen with its approval; before that, and long ago, its billable minutes say it.
        $rows = ApprovedEntries::within(TimeEntry::query()->whereIn('user_id', $userIds), $from, $to)->select(['user_id', 'status', 'billable'])
            ->selectRaw('case when billable_minutes <> 0 then 1 else 0 end as billed, sum(duration_minutes) as minutes')
            ->groupBy('user_id', 'status', 'billable')->groupByRaw('case when billable_minutes <> 0 then 1 else 0 end')->toBase()->get();
        foreach ($rows as $row) {
            if (! is_string($row->user_id ?? null) || ! is_numeric($row->minutes ?? null)) {
                continue;
            }
            // Whole minutes; some databases hand sums and flags back as strings.
            $minutes = (int) $row->minutes;
            $customer = filter_var($row->billable ?? $row->billed ?? false, FILTER_VALIDATE_BOOLEAN);
            $sum = $booked[$row->user_id] ?? ['booked' => 0, 'customer' => 0, 'open' => 0, 'customer_open' => 0];
            $open = ($row->status ?? '') === 'approved' ? 0 : $minutes;
            $booked[$row->user_id] = ['booked' => $sum['booked'] + $minutes, 'customer' => $sum['customer'] + ($customer ? $minutes : 0), 'open' => $sum['open'] + $open, 'customer_open' => $sum['customer_open'] + ($customer ? $open : 0)];
        }
        $result = [];
        foreach ($userIds as $id) {
            $days = $available[$id] ?? [];
            $free = $available === null ? null : array_sum(array_column($days, 'free'));
            $sum = $booked[$id] ?? ['booked' => 0, 'customer' => 0, 'open' => 0, 'customer_open' => 0];
            $result[$id] = [
                'available_minutes' => $free, 'assumed' => in_array(true, array_column($days, 'assumed'), true),
                'booked_minutes' => $sum['booked'], 'customer_minutes' => $sum['customer'], 'customer_open_minutes' => $sum['customer_open'], 'open_minutes' => $sum['open'],
                'booked_percent' => self::share($sum['booked'], $free), 'utilization_percent' => self::share($sum['customer'], $free),
            ];
        }

        return $result;
    }

    /** Whole percent, half up; not known where nothing was available. */
    public static function share(int $minutes, ?int $available): ?int
    {
        return $available === null || $available <= 0 ? null : BigRational::of($minutes)->multipliedBy(100)->dividedBy($available)->toScale(0, RoundingMode::HalfUp)->toInt();
    }
}
