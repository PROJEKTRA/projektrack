<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Absences\Domain;

use App\Audit\AuditLog;
use App\Models\User;
use App\Users\PersonReturned;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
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
     * @return array{since: string|null, before: int, balance: int, months: list<array{month: string, target: int, worked: int, absent: int, adjusted: int, balance: int}>} balances are running sums since the first working time
     */
    public function year(string $userId, int $year): array
    {
        $times = $this->calendar->times($userId);
        $adjustments = TimeAdjustment::query()->where('user_id', $userId)->whereDate('day', '<=', min("{$year}-12-31", $this->calendar->today()))->orderBy('day')->get();
        $start = $times === [] ? null : $times[0]->valid_from->toDateString();
        // Nobody has hours to work after the day they left (BL-177), until they are back.
        $away = $this->away($userId);
        $last = min("{$year}-12-31", CarbonImmutable::parse($this->calendar->today(), 'UTC')->subDay()->toDateString());

        $sums = [];
        foreach ($adjustments as $adjustment) {
            $month = substr($adjustment->day->toDateString(), 0, 7);
            $sums[$month]['adjusted'] = ($sums[$month]['adjusted'] ?? 0) + $adjustment->minutes;
        }
        if ($start !== null && $start <= $last) {
            $off = $this->calendar->off([$userId], $start, $last)[$userId];
            $absences = self::absent($userId, $start, $last, AbsenceRequest::creditedTypes());
            // The account may be closed before the last days off for overtime: those still use it up.
            $used = $away === [] ? [] : self::absent($userId, $away[0][0], $last, ['overtime']);
            $worked = $this->time->minutesByDay($userId, $start, $last);
            foreach (WorkCalendar::dates($start, $last) as $date) {
                $target = isset($off[$date]) ? 0 : (WorkingTime::minutesOn($times, $date) ?? 0);
                $month = substr($date, 0, 7);
                if (array_any($away, fn (array $period): bool => $date >= $period[0] && $date <= $period[1])) {
                    if (isset($used[$date])) {
                        $sums[$month]['target'] = ($sums[$month]['target'] ?? 0) + DayParts::minutesOff($used[$date], $target);
                    }

                    continue;
                }
                $sums[$month]['target'] = ($sums[$month]['target'] ?? 0) + $target;
                $sums[$month]['worked'] = ($sums[$month]['worked'] ?? 0) + ($worked[$date] ?? 0);
                $sums[$month]['absent'] = ($sums[$month]['absent'] ?? 0) + DayParts::minutesOff($absences[$date] ?? null, $target);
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

        return ['since' => $start, 'before' => $before, 'balance' => $balance, 'months' => $months];
    }

    /**
     * Approved absences by day.
     *
     * @param  list<string>  $types
     * @return array<string, Collection<int, AbsenceDay>>
     */
    private static function absent(string $userId, string $from, string $to, array $types): array
    {
        $days = [];
        foreach (AbsenceDay::query()->where('user_id', $userId)->whereDate('day', '>=', $from)->whereDate('day', '<=', $to)
            ->whereHas('request', fn ($q) => $q->where('status', 'approved')->whereIn('type', $types))->get() as $row) {
            ($days[$row->day->toDateString()] ??= new Collection)->push($row);
        }

        return $days;
    }

    /** The last day hours to work are counted for, of somebody who left. */
    public function until(User $person): ?string
    {
        return $person->deactivated_at === null ? null : $this->calendar->dayOf($person->deactivated_at);
    }

    /** Somebody who left is back: the days between count as they did while the person was away. */
    public function returned(PersonReturned $event): void
    {
        $from = CarbonImmutable::parse($this->calendar->dayOf($event->left), 'UTC')->addDay()->toDateString();
        $to = CarbonImmutable::parse($this->calendar->today(), 'UTC')->subDay()->toDateString();
        if ($from <= $to) {
            AwayPeriod::query()->create(['user_id' => $event->person->id, 'first_day' => $from, 'last_day' => $to]);
        }
    }

    /** @return list<array{0: string, 1: string}> first and last day of each time the person was away, in order; the last one may still go on */
    private function away(string $userId): array
    {
        $away = array_values(AwayPeriod::query()->where('user_id', $userId)->orderBy('first_day')->get()
            ->map(fn (AwayPeriod $p): array => [$p->first_day->toDateString(), $p->last_day->toDateString()])->all());
        $left = User::query()->find($userId)?->deactivated_at;
        if ($left !== null) {
            $away[] = [CarbonImmutable::parse($this->calendar->dayOf($left), 'UTC')->addDay()->toDateString(), '9999-12-31'];
        }

        return $away;
    }

    /**
     * The working time from a day on; on the same day it replaces what was set.
     * Absences from then on are counted anew, in the days the person works now.
     *
     * @param  list<int>  $minutes  from Monday to Sunday
     * @return array{time: WorkingTime, recounted: array<string, array<string, int>>}
     */
    public function set(User $person, string $from, array $minutes, User $actor): array
    {
        return DB::transaction(function () use ($person, $from, $minutes, $actor): array {
            User::query()->whereKey($person->id)->lockForUpdate()->firstOrFail();
            $old = WorkingTime::query()->where('user_id', $person->id)->whereDate('valid_from', $from)->first();
            $was = $old?->minutes;
            $row = $old ?? new WorkingTime(['user_id' => $person->id, 'valid_from' => $from]);
            $row->fill(['minutes' => $minutes])->save();
            $recounted = $this->recount($person, $from, $actor);
            $this->audit->record('absences.working_time.set', $person, ['from' => $from, 'minutes' => $minutes, 'was' => $was, ...($recounted === [] ? [] : ['recounted' => $recounted])], $actor);

            return ['time' => $row, 'recounted' => $recounted];
        }, 3);
    }

    /**
     * The days of requested and approved absences from a day on, as if they were
     * asked for today. Earlier days stay.
     *
     * @return array<string, array<string, int>> by request, those that changed: half days as "was" and "now", hours as "was_minutes" and "now_minutes", each with the length of the day they are a part of
     */
    public function recount(User $person, string $from, User $actor): array
    {
        $userId = $person->id;
        $changed = [];
        $taken = [];
        // Only when the change stays: a preview takes it back.
        $tell = fn (string $start, string $end) => DB::afterCommit(fn () => $person->notify(new AbsenceNotice('recounted', $actor->name, $start, $end)));
        // Hours last: they take what days leave of a day.
        foreach (AbsenceRequest::query()->where('user_id', $userId)->whereIn('status', AbsenceRequest::LIVE)->whereDate('end_date', '>=', $from)->orderByRaw('case when minutes is null then 0 else 1 end')->orderBy('start_date')->orderBy('id')->lockForUpdate()->get() as $request) {
            [$start, $end] = [$request->start_date->toDateString(), $request->end_date->toDateString()];
            $hours = fn (string $when, ?AbsenceDay $day): array => ["{$when}_minutes" => $day->minutes ?? 0, "{$when}_day_minutes" => $day->day_minutes ?? 0];
            $was = $request->minutes === null ? [] : $hours('was', AbsenceDay::query()->where('request_id', $request->id)->first());
            AbsenceDay::query()->where('request_id', $request->id)->whereDate('day', '>=', $from)->delete();
            if ($request->minutes !== null) {
                // The same hours of a longer or shorter day are another part of it.
                $now = $hours('now', $this->recountHours($request, $start));
                if (array_values($now) !== array_values($was)) {
                    $changed[$request->id] = [...$was, ...$now];
                    $tell($start, $end);
                }

                continue;
            }
            foreach ($this->calendar->workingDays($userId, max($from, $start), $end) as $date) {
                $halves = ($request->half_start && $date === $start) || ($request->half_end && $date === $end) ? 1 : 2;
                // A day that was free may lie in two requests.
                $halves = min($halves, 2 - ($taken[$date] ?? 0));
                if ($halves > 0) {
                    AbsenceDay::query()->create(['request_id' => $request->id, 'user_id' => $userId, 'day' => $date, 'halves' => $halves]);
                    $taken[$date] = ($taken[$date] ?? 0) + $halves;
                }
            }
            $now = array_sum(AbsenceDay::query()->where('request_id', $request->id)->get()->map(fn (AbsenceDay $d): int => $d->halves)->all());
            if ($now !== $request->halves) {
                $changed[$request->id] = ['was' => $request->halves, 'now' => $now];
                $request->update(['halves' => $now]);
                // Fewer or more days of vacation: the person hears of it.
                $tell($start, $end);
            }
        }

        return $changed;
    }

    /** The hours of a request on the day as the person works it now; what the day no longer has is not taken. */
    private function recountHours(AbsenceRequest $request, string $date): ?AbsenceDay
    {
        $target = $this->calendar->workingDays($request->user_id, $date, $date) === [] ? 0 : (WorkingTime::minutesOn($this->calendar->times($request->user_id), $date) ?? 0);
        $others = AbsenceDay::query()->where('user_id', $request->user_id)->whereDate('day', $date)->get()->toBase();
        $minutes = max(0, min($this->calendar->minutesBetween($date, $request->from_time ?? '00:00', $request->to_time ?? '00:00'), $target - DayParts::minutesOff($others, $target)));
        $request->update(['minutes' => $minutes]);

        return $minutes === 0 ? null : AbsenceDay::query()->create(['request_id' => $request->id, 'user_id' => $request->user_id, 'day' => $date, 'halves' => 0, 'minutes' => $minutes, 'day_minutes' => $target]);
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
