<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Absences\Domain;

use App\Models\User;
use App\Privacy\Mentions;
use App\Privacy\PersonalRecords;
use Illuminate\Support\Facades\Crypt;

/** Absences of a person (S-1765, S-1766): the days stay for the accounts, what tells about the person goes. */
final class PersonalAbsences implements PersonalRecords
{
    public function area(): string
    {
        return 'absences';
    }

    public function export(User $person): array
    {
        return [
            'absences' => array_values(AbsenceRequest::query()->where('user_id', $person->id)->orderBy('start_date')->get()->map(fn (AbsenceRequest $a): array => [
                'kind' => $a->type, 'from' => $a->start_date->toDateString(), 'to' => $a->end_date->toDateString(), 'days' => $a->halves / 2, ...($a->minutes === null ? [] : ['from_time' => $a->from_time, 'to_time' => $a->to_time, 'minutes' => $a->minutes]), 'state' => $a->status, 'note' => $a->note, 'answer' => $a->decision_note, 'answered' => $a->decided_at?->toIso8601ZuluString(),
            ])->all()),
            'vacation_per_year' => array_values(Allowance::query()->where('user_id', $person->id)->orderBy('year')->get()->map(fn (Allowance $a): array => ['year' => $a->year, 'days' => $a->halves === null ? null : $a->halves / 2, 'days_from_the_year_before' => round(($a->carried_halves + $a->carried_parts / DayParts::HALF) / 2, 4)])->all()),
            'working_time' => array_values(WorkingTime::query()->where('user_id', $person->id)->orderBy('valid_from')->get()->map(fn (WorkingTime $w): array => ['from' => $w->valid_from->toDateString(), 'minutes_monday_to_sunday' => $w->minutes])->all()),
            'time_away' => array_values(AwayPeriod::query()->where('user_id', $person->id)->orderBy('first_day')->get()->map(fn (AwayPeriod $p): array => ['from' => $p->first_day->toDateString(), 'to' => $p->last_day->toDateString()])->all()),
            'changes_of_overtime' => array_values(TimeAdjustment::query()->where('user_id', $person->id)->orderBy('day')->get()->map(fn (TimeAdjustment $t): array => ['day' => $t->day->toDateString(), 'minutes' => $t->minutes, 'reason' => $t->reason])->all()),
            'region_of_holidays' => array_values(UserRegion::query()->where('user_id', $person->id)->get()->map(fn (UserRegion $r): array => ['region' => $r->region])->all()),
            'region_of_holidays_before' => array_values(RegionChange::query()->where('user_id', $person->id)->orderBy('valid_from')->get()->map(fn (RegionChange $c): array => ['until_the_day_before' => $c->valid_from->toDateString(), 'region' => $c->region_before])->all()),
            'pay_status' => array_values(PayStatus::query()->where('user_id', $person->id)->orderBy('valid_from')->get()->map(fn (PayStatus $p): array => ['from' => $p->valid_from->toDateString(), 'status' => $p->status, 'rule' => $p->rule])->all()),
        ];
    }

    public function open(User $person): array
    {
        $count = AbsenceRequest::query()->where('user_id', $person->id)->where('status', 'requested')->count();

        return $count === 0 ? [] : [['text' => __('absences:privacy.open', ['count' => $count]), 'waits' => true]];
    }

    public function forget(User $person, string $former): void
    {
        AbsenceRequest::query()->where('user_id', $person->id)->update(['note' => null, 'decision_note' => null]);
        // The reason stays: hours paid out rest on it. Past the model, which refuses every change, only the name in it goes.
        foreach (TimeAdjustment::query()->where('user_id', $person->id)->get() as $change) {
            if (Mentions::in($change->reason, $person)) {
                TimeAdjustment::query()->whereKey($change->id)->toBase()->update(['reason' => Crypt::encryptString(Mentions::replace($change->reason, $person, $former))]);
            }
        }
        // Pay status and region of holidays stay: hours owed, surcharges and the hours for payroll are computed from them.
    }
}
