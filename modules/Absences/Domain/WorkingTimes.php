<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Absences\Domain;

use App\Audit\AuditLog;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Timesheets\Contracts\WorkedTime;

/**
 * Target and booked hours of a person and the overtime that comes of them
 * (PRD-TIME-12). Computed on every view, so a late booking or absence counts
 * at once. Whole minutes.
 *
 * @phpstan-type Figures array{target: int, worked: int, absent: int, adjusted: int, balance: int}
 */
final class WorkingTimes
{
    public function __construct(private readonly WorkCalendar $calendar, private readonly WorkedTime $time, private readonly AuditLog $audit) {}

    /**
     * The months of a year up to yesterday. Public holidays and company days
     * have no target; an approved absence counts as if the hours were worked,
     * except time off for overtime, which is what the overtime is used for.
     *
     * @return array{before: int, balance: int, months: list<array{month: string, target: int, worked: int, absent: int, adjusted: int, balance: int}>} balances are running sums since the first working time
     */
    public function year(string $userId, int $year): array
    {
        $times = WorkingTime::of($userId);
        $adjustments = TimeAdjustment::query()->where('user_id', $userId)->whereDate('day', '<=', "{$year}-12-31")->orderBy('day')->get();
        $start = $times === [] ? null : $times[0]->valid_from->toDateString();
        $last = min("{$year}-12-31", CarbonImmutable::parse($this->calendar->today(), 'UTC')->subDay()->toDateString());

        $sums = [];
        foreach ($adjustments as $adjustment) {
            $month = substr($adjustment->day->toDateString(), 0, 7);
            $sums[$month]['adjusted'] = ($sums[$month]['adjusted'] ?? 0) + $adjustment->minutes;
        }
        if ($start !== null && $start <= $last) {
            $off = $this->calendar->daysOff($this->calendar->regions([$userId])[$userId], $start, $last);
            $absences = AbsenceDay::query()->where('user_id', $userId)->whereDate('day', '>=', $start)->whereDate('day', '<=', $last)
                ->whereHas('request', fn ($q) => $q->where('status', 'approved')->whereIn('type', AbsenceRequest::creditedTypes()))
                ->get()->groupBy(fn (AbsenceDay $d): string => $d->day->toDateString())->map(fn ($days): int => min(2, array_sum($days->map(fn (AbsenceDay $d): int => $d->halves)->all())))->all();
            $worked = $this->time->minutesByDay($userId, $start, $last);
            foreach (WorkCalendar::dates($start, $last) as $date) {
                $target = isset($off[$date]) ? 0 : (WorkingTime::minutesOn($times, $date) ?? 0);
                $month = substr($date, 0, 7);
                $sums[$month]['target'] = ($sums[$month]['target'] ?? 0) + $target;
                $sums[$month]['worked'] = ($sums[$month]['worked'] ?? 0) + ($worked[$date] ?? 0);
                $sums[$month]['absent'] = ($sums[$month]['absent'] ?? 0) + intdiv($target * ($absences[$date] ?? 0), 2);
            }
        }
        ksort($sums);

        $balance = 0;
        $before = 0;
        $months = [];
        foreach ($sums as $month => $sum) {
            $figures = ['target' => $sum['target'] ?? 0, 'worked' => $sum['worked'] ?? 0, 'absent' => $sum['absent'] ?? 0, 'adjusted' => $sum['adjusted'] ?? 0];
            $balance += $figures['worked'] + $figures['absent'] + $figures['adjusted'] - $figures['target'];
            if ($month < "{$year}-01") {
                $before = $balance;
            } else {
                $months[] = ['month' => (string) $month, ...$figures, 'balance' => $balance];
            }
        }

        return ['before' => $before, 'balance' => $balance, 'months' => $months];
    }

    /**
     * The working time from a day on; on the same day it replaces what was set.
     *
     * @param  list<int>  $minutes  from Monday to Sunday
     */
    public function set(User $person, string $from, array $minutes, User $actor): WorkingTime
    {
        return DB::transaction(function () use ($person, $from, $minutes, $actor): WorkingTime {
            User::query()->whereKey($person->id)->lockForUpdate()->firstOrFail();
            $old = WorkingTime::query()->where('user_id', $person->id)->whereDate('valid_from', $from)->first();
            $was = $old?->minutes;
            $row = $old ?? new WorkingTime(['user_id' => $person->id, 'valid_from' => $from]);
            $row->fill(['minutes' => $minutes])->save();
            $this->audit->record('absences.working_time.set', $person, ['from' => $from, 'minutes' => $minutes, 'was' => $was], $actor);

            return $row;
        }, 3);
    }

    public function adjust(User $person, string $day, int $minutes, string $reason, User $actor): TimeAdjustment
    {
        if ($minutes === 0) {
            throw ValidationException::withMessages(['minutes' => __('absences:errors.adjustment')]);
        }

        return DB::transaction(function () use ($person, $day, $minutes, $reason, $actor): TimeAdjustment {
            $row = TimeAdjustment::query()->create(['user_id' => $person->id, 'day' => $day, 'minutes' => $minutes, 'reason' => $reason, 'created_by' => $actor->id]);
            $this->audit->record('absences.working_time.adjusted', $person, ['day' => $day, 'minutes' => $minutes], $actor);

            return $row;
        });
    }
}
