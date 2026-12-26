<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Absences\Http;

use App\Audit\AuditLog;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\TenantModules;
use App\Users\Departments;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Absences\Domain\Absences;
use Modules\Absences\Domain\DayParts;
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
        // For who manages absences: the people of a department side by side (S-1855).
        $departments = $manage ? app(Departments::class)->of(self::people(...)) : [];
        $department = Departments::chosen($request->query('department_id'), $departments);

        return Inertia::render('Absences::WorkingTime', [
            'year' => $year,
            'person' => $person->only(['id', 'name']),
            'departments' => $departments,
            'department' => $department === null ? null : ['id' => $department, ...self::ofDepartment($department, $year, $times)],
            'people' => $manage ? self::people()->orderByRaw('case when deactivated_at is null then 0 else 1 end')->orderBy('name')->orderBy('id')->get()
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

    public function preview(Request $request, string $person, WorkingTimes $times, Absences $absences, WorkCalendar $calendar, AuditLog $audit): JsonResponse
    {
        return response()->json(self::previewed($request, User::query()->whereNull('anonymized_at')->findOrFail($person), $this->currentUser($request), $times, $absences, $calendar, $audit));
    }

    /**
     * The vacation of the year before and after a change of the working time, which is taken back (S-1854).
     *
     * @return array{year: int, before: array{days: int, minutes: int, day_minutes: int}, after: array{days: int, minutes: int, day_minutes: int}, recounted: int} days are half days
     */
    public static function previewed(Request $request, User $person, User $actor, WorkingTimes $times, Absences $absences, WorkCalendar $calendar, AuditLog $audit): array
    {
        $request->validate(['valid_from' => ['required', 'date_format:Y-m-d']]);
        $from = $request->string('valid_from')->toString();
        $year = (int) substr($from, 0, 4);
        $balance = function () use ($absences, $calendar, $person, $year, $from): array {
            $now = $absences->balance($person->id, $year, $from);

            return ['days' => $now['left'], 'minutes' => $now['minutes']['left'] ?? 0, 'day_minutes' => DayParts::length($calendar->times($person->id), $from)];
        };
        $before = $balance();

        return $audit->rehearse(function () use ($request, $person, $actor, $times, $year, $before, $balance): array {
            $recounted = count(self::set($request, $person, $actor, $times)['recounted']);

            return ['year' => $year, 'before' => $before, 'after' => $balance(), 'recounted' => $recounted];
        });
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

    /** @return Builder<User> who left as well: their hours are settled here */
    public static function people(): Builder
    {
        return User::query()->whereNull('anonymized_at')->whereNotIn('user_type', ['portal', 'service']);
    }

    /**
     * The year of each person of a department, 50 at a time; shared with the API.
     *
     * @return array{people: list<array{id: string, name: string, active: bool, until: string|null, since: string|null, before: int, target: int, worked: int, absent: int, adjusted: int, balance: int}>, page: int, pages: int}
     */
    public static function ofDepartment(string $id, int $year, WorkingTimes $times): array
    {
        $page = self::people()->where('department_id', $id)->orderBy('name')->orderBy('id')->paginate(50);
        $people = array_map(function (User $u) use ($year, $times): array {
            $figures = $times->year($u->id, $year);
            $sum = fn (string $of): int => array_sum(array_map(intval(...), array_column($figures['months'], $of)));

            return ['id' => $u->id, 'name' => $u->name, 'active' => $u->deactivated_at === null, 'until' => $times->until($u), 'since' => $figures['since'], 'before' => $figures['before'], 'target' => $sum('target'), 'worked' => $sum('worked'), 'absent' => $sum('absent'), 'adjusted' => $sum('adjusted'), 'balance' => $figures['balance']];
        }, array_values($page->items()));

        return ['people' => $people, 'page' => $page->currentPage(), 'pages' => $page->lastPage()];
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

    /** @return array{time: WorkingTime, recounted: array<string, array<string, int>>} */
    public static function set(Request $request, User $person, User $actor, WorkingTimes $times): array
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
