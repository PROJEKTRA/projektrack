<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Absences\Domain;

use App\Audit\AuditLog;
use App\I18n\Week;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Modules\Timesheets\Contracts\WorkedTime;

/**
 * Booked hours by work week as the law pays them, for payroll (PRD-US-06).
 * Computed on every view.
 */
final class Overtime
{
    public function __construct(private readonly WorkedTime $time, private readonly AuditLog $audit) {}

    /**
     * The whole weeks a period touches, of people with a status.
     *
     * @return list<array{person: string, name: string, week: string, status: string, rule: string|null, regular: int, half: int, double: int}>
     */
    public function weeks(string $from, string $to): array
    {
        $first = Week::first(CarbonImmutable::parse($from, 'UTC'));
        $last = Week::first(CarbonImmutable::parse($to, 'UTC'))->addDays(6)->toDateString();
        $statuses = PayStatus::query()->whereDate('valid_from', '<=', $last)->orderBy('valid_from')->get()->groupBy('user_id');
        $rows = [];
        foreach (User::query()->whereIn('id', $statuses->keys()->all())->orderBy('name')->orderBy('id')->get() as $person) {
            $worked = $this->time->minutesByDay($person->id, $first->toDateString(), $last);
            for ($week = $first; $week->toDateString() <= $last; $week = $week->addWeek()) {
                $start = $week->toDateString();
                $status = $statuses->get($person->id)?->last(fn (PayStatus $s): bool => $s->valid_from->toDateString() <= $start);
                $days = array_map(fn (int $i): int => max(0, $worked[$week->addDays($i)->toDateString()] ?? 0), range(0, 6));
                if ($status === null || array_sum($days) === 0) {
                    continue;
                }
                $paid = $status->rule === null ? ['regular' => array_sum($days), 'half' => 0, 'double' => 0] : OvertimeLaw::week($status->rule, $days);
                $rows[] = ['person' => $person->id, 'name' => $person->name, 'week' => $start, 'status' => $status->status, 'rule' => $status->rule, ...$paid];
            }
        }

        return $rows;
    }

    /** From a day on; on the same day it replaces what was set. A week follows what holds on its first day. */
    public function set(User $person, string $from, string $status, ?string $rule, User $actor): PayStatus
    {
        $rule = $status === 'nonexempt' ? ($rule ?? 'us') : null;

        return DB::transaction(function () use ($person, $from, $status, $rule, $actor): PayStatus {
            User::query()->whereKey($person->id)->lockForUpdate()->firstOrFail();
            $row = PayStatus::query()->where('user_id', $person->id)->whereDate('valid_from', $from)->first() ?? new PayStatus(['user_id' => $person->id, 'valid_from' => $from]);
            $was = $row->exists ? [$row->status, $row->rule] : null;
            $row->fill(['status' => $status, 'rule' => $rule])->save();
            $this->audit->record('absences.pay_status.set', $person, ['from' => $from, 'status' => $status, 'rule' => $rule, 'was' => $was], $actor);

            return $row;
        }, 3);
    }
}
