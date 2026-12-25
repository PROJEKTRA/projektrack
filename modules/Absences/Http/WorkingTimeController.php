<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Absences\Http;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\TenantModules;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Absences\Domain\TimeAdjustment;
use Modules\Absences\Domain\WorkCalendar;
use Modules\Absences\Domain\WorkingTime;
use Modules\Absences\Domain\WorkingTimes;

/**
 * Own hours against the working time; who manages absences sees and sets those of everybody (PRD-TIME-12).
 */
class WorkingTimeController extends Controller
{
    public function index(Request $request, WorkingTimes $times, WorkCalendar $calendar): Response
    {
        $viewer = $this->currentUser($request);
        $manage = $viewer->can('absences.manage');
        $person = self::person($request, $viewer);
        $year = AbsenceController::year($request, $calendar);

        return Inertia::render('Absences::WorkingTime', [
            'year' => $year,
            'person' => $person->only(['id', 'name']),
            'people' => $manage ? User::query()->whereNull('anonymized_at')->whereNotIn('user_type', ['portal', 'service'])->orderByRaw('case when deactivated_at is null then 0 else 1 end')->orderBy('name')->orderBy('id')->get()
                // Who left stays here for the settlement.
                ->map(fn (User $u): array => ['value' => $u->id, 'text' => $u->deactivated_at === null ? $u->name : "{$u->name} (".__('core:users.inactive').')'])->all() : [],
            ...self::figures($person, $year, $times),
            'today' => $calendar->today(),
            'canManage' => $manage,
            'tabs' => AbsenceController::tabs($viewer),
        ]);
    }

    public function update(Request $request, string $person, WorkingTimes $times): RedirectResponse
    {
        self::set($request, User::query()->whereNull('anonymized_at')->findOrFail($person), $this->currentUser($request), $times);

        return to_route('absences.working_time.index', ['person' => $person]);
    }

    public function adjust(Request $request, string $person, WorkingTimes $times): RedirectResponse
    {
        $row = self::addAdjustment($request, User::query()->whereNull('anonymized_at')->findOrFail($person), $this->currentUser($request), $times);

        return to_route('absences.working_time.index', ['person' => $person, 'year' => $row->day->year]);
    }

    /** The person asked for, only for those who manage absences; everything below is shared with the API. */
    public static function person(Request $request, User $viewer): User
    {
        abort_unless(app(TenantModules::class)->isEnabled('timesheets'), 404);
        $id = $request->query('person');
        if (! is_string($id) || strtolower($id) === $viewer->id) {
            return $viewer;
        }
        abort_unless($viewer->can('absences.manage'), 403);

        return User::query()->findOrFail(strtolower($id));
    }

    /** @return array<string, mixed> */
    public static function figures(User $person, int $year, WorkingTimes $times): array
    {
        return [
            ...$times->year($person->id, $year),
            'until' => $times->until($person),
            'times' => array_map(fn (WorkingTime $t): array => ['valid_from' => $t->valid_from->toDateString(), 'minutes' => $t->minutes], WorkingTime::of($person->id)),
            // The usual week of the company counts until the first own working time (S-1788).
            'usual' => array_map(fn (WorkingTime $t): array => ['valid_from' => $t->valid_from->toDateString(), 'minutes' => $t->minutes], array_values(array_filter(app(WorkCalendar::class)->times($person->id), fn (WorkingTime $t): bool => ! $t->exists))),
            'adjustments' => array_values(TimeAdjustment::query()->where('user_id', $person->id)->whereDate('day', '>=', "{$year}-01-01")->whereDate('day', '<=', "{$year}-12-31")->orderBy('day')->orderBy('id')->get()
                ->map(fn (TimeAdjustment $a): array => ['id' => $a->id, 'day' => $a->day->toDateString(), 'minutes' => $a->minutes, 'reason' => $a->reason])->all()),
        ];
    }

    public static function set(Request $request, User $person, User $actor, WorkingTimes $times): WorkingTime
    {
        AllowanceController::refuseOwn($person, $actor, 'valid_from');
        /** @var array{valid_from: string, minutes: list<int|string>} $data */
        $data = Validator::make($request->all(), ['valid_from' => ['required', 'date_format:Y-m-d', 'after:2000-01-01', 'before:2100-01-01'], 'minutes' => ['required', 'list', 'size:7'], 'minutes.*' => ['required', 'integer', 'between:0,1440']])->validate();

        return $times->set($person, $data['valid_from'], array_map(fn (int|string $m): int => (int) $m, $data['minutes']), $actor);
    }

    public static function addAdjustment(Request $request, User $person, User $actor, WorkingTimes $times): TimeAdjustment
    {
        AllowanceController::refuseOwn($person, $actor, 'minutes');
        $request->validate(['day' => ['required', 'date_format:Y-m-d', 'after:2000-01-01', 'before:2100-01-01'], 'minutes' => ['required', 'integer', 'between:-600000,600000'], 'reason' => ['required', 'string', 'max:500']]);

        return $times->adjust($person, $request->string('day')->toString(), $request->integer('minutes'), $request->string('reason')->toString(), $actor);
    }
}
