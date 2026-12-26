<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Absences\Http;

use App\Authorization\StandIn;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\TenantModules;
use App\SavedViews\MovingMonth;
use App\SavedViews\SavedViews;
use App\Settings\Settings;
use App\Tenancy\TenantContext;
use App\Users\Departments;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Absences\Domain\AbsenceRequest;
use Modules\Absences\Domain\Absences;
use Modules\Absences\Domain\Approvers;
use Modules\Absences\Domain\Conflicts;
use Modules\Absences\Domain\Deputies;
use Modules\Absences\Domain\TeamCalendar;
use Modules\Absences\Domain\WorkCalendar;
use Modules\Timesheets\Contracts\WorkedTime;

/**
 * Own absences, the team month and decisions (S-0998).
 */
class AbsenceController extends Controller
{
    public function index(Request $request, Absences $absences, WorkCalendar $calendar, Conflicts $conflicts, Deputies $deputies): Response
    {
        $user = $this->currentUser($request);
        $year = self::year($request, $calendar);

        return Inertia::render('Absences::Absences', [
            'year' => $year,
            'balance' => $absences->balance($user->id, $year),
            'absences' => self::own($user, $year, $absences),
            'types' => array_keys(AbsenceRequest::TYPES),
            // Sorts the company allows by the hour (S-1854).
            'hourly' => app(Settings::class)->get('absences.hourly') === true ? AbsenceRequest::HOURLY : [],
            'deputies' => $absences->visibleTo($user)->whereKeyNot($user->id)->orderBy('name')->get()->map(fn (User $u): array => ['value' => $u->id, 'text' => $u->name])->all(),
            'today' => $calendar->today(),
            // Only when the form asks (PRD-ABS-06).
            'conflicts' => Inertia::optional(fn (): array => self::conflicts($request, $user, $conflicts)),
            // For whom the user decides on time and expenses today (S-1844).
            'standsFor' => array_map(fn (StandIn $s): array => ['name' => $s->person->name, 'until' => $s->until, 'secondFactor' => $deputies->asksSecondFactor($s, $user)], $deputies->all($user)),
            'tabs' => self::tabs($user),
        ]);
    }

    /** @return list<array<string, mixed>> what an absence of the user would meet */
    public static function conflicts(Request $request, User $user, Conflicts $conflicts): array
    {
        $request->validate(['from' => ['required', 'date_format:Y-m-d'], 'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from']]);

        return $conflicts->of($user, $user, $request->string('from')->toString(), $request->string('to')->toString());
    }

    public function store(Request $request, Absences $absences): RedirectResponse
    {
        $absence = $absences->request($this->currentUser($request), self::input($request));
        Inertia::flash('toast', ['type' => 'success', 'message' => __($absence->status === 'approved' ? 'absences:toast.approved_alone' : 'absences:toast.requested')]);

        return to_route('absences.index', ['year' => $absence->start_date->year]);
    }

    public function cancel(Request $request, string $absence, Absences $absences): RedirectResponse
    {
        $user = $this->currentUser($request);
        $row = self::cancelled($request, $user, $absence, $absences);
        Inertia::flash('toast', ['type' => 'success', 'message' => __('absences:toast.cancelled')]);

        if ($row->user_id === $user->id) {
            return to_route('absences.index', ['year' => $row->start_date->year]);
        }
        // Three months stay as they were; one month goes where the absence is.
        $month = $request->query('month');
        $shown = self::months($request->query('view')) === 3 && is_string($month) && MovingMonth::of($month, $row->start_date->toDateString()) !== null ? $month : null;
        $project = $request->query('project_id');

        return to_route('absences.team', [...($shown === null ? ['month' => $row->start_date->format('Y-m')] : ['month' => $shown, 'view' => 'quarter']), ...(is_string($project) && $project !== '' ? ['project_id' => $project] : [])]);
    }

    public function endDeputy(Request $request, string $absence, Absences $absences): RedirectResponse
    {
        self::withoutDeputy($this->currentUser($request), $absence, $absences);
        Inertia::flash('toast', ['type' => 'success', 'message' => __('absences:toast.deputy_ended')]);

        return back();
    }

    /** Shared with the API: for the person, and for who decides on them. */
    public static function withoutDeputy(User $user, string $id, Absences $absences): AbsenceRequest
    {
        self::ensureConcerned($user);
        $row = AbsenceRequest::query()->findOrFail($id);
        abort_unless($row->user_id === $user->id || $absences->mayDecideOn($user, $row->user_id), 404);
        $absences->endDeputy($user, $row);

        return $row->refresh();
    }

    /** Shared with the API. */
    public static function cancelled(Request $request, User $user, string $id, Absences $absences): AbsenceRequest
    {
        self::ensureConcerned($user);
        $row = AbsenceRequest::query()->findOrFail($id);
        $own = $row->user_id === $user->id;
        // What the user may not see is not there.
        abort_unless($own || $absences->mayDecideOn($user, $row->user_id), 404);
        $request->validate(['reason' => [$own ? 'nullable' : 'required', 'string', 'max:500']]);
        $absences->cancel($user, $row, self::reason($request));

        return $row;
    }

    public function team(Request $request, TeamCalendar $team, WorkCalendar $calendar, TeamViews $views): Response
    {
        $user = $this->currentUser($request);
        $month = MovingMonth::of($request->query('month'), $calendar->today()) ?? substr($calendar->today(), 0, 7);
        $start = CarbonImmutable::parse("{$month}-01", 'UTC');

        $months = self::months($request->query('view'));
        $projects = $team->projects($user);
        // One that is gone by now shows everybody, as in the list of users.
        $project = Departments::chosen($request->query('project_id'), $projects);
        $departments = $team->departments($user);
        $department = Departments::chosen($request->query('department_id'), $departments);

        return Inertia::render('Absences::Team', [
            'month' => $month,
            'view' => [1 => 'month', 3 => 'quarter', 12 => 'year'][$months],
            'projects' => $projects,
            'project' => $project,
            'departments' => $departments,
            'department' => $department,
            'address' => (object) $views->fit($request->query(), $user, ''),
            'saved' => app(SavedViews::class)->bar('team_calendar', $user, $request),
            'previous' => $start->subMonths($months)->format('Y-m'),
            'next' => $start->addMonths($months)->format('Y-m'),
            'today' => $calendar->today(),
            ...($months === 12 ? $team->year($user, $start->year, $project, $department) : $team->month($user, $month, $months, $project, $department)),
            'tabs' => self::tabs($user),
        ]);
    }

    public function approvals(Request $request, Absences $absences, Conflicts $conflicts, Approvers $chosen): Response
    {
        $user = $this->currentUser($request);
        self::ensureApprover($user);

        return Inertia::render('Absences::Approvals', ['requests' => self::waiting($user, $absences, $conflicts, $chosen), 'tabs' => self::tabs($user)]);
    }

    public function decide(Request $request, Absences $absences): RedirectResponse
    {
        $count = self::decision($request, $this->currentUser($request), $absences);
        Inertia::flash('toast', ['type' => 'success', 'message' => __('absences:toast.decided', ['count' => $count])]);

        return to_route('absences.approvals.index');
    }

    public static function decision(Request $request, User $user, Absences $absences): int
    {
        self::ensureApprover($user);
        /** @var array{ids: list<string>, decision: string, reason?: string|null} $data */
        $data = Validator::make($request->all(), [
            'ids' => ['required', 'list', 'min:1', 'max:200'],
            'ids.*' => ['ulid'],
            'decision' => ['required', Rule::in(['approve', 'reject'])],
            'reason' => ['nullable', 'required_if:decision,reject', 'string', 'max:500'],
        ])->validate();

        return $absences->decide($user, array_map(strtolower(...), $data['ids']), $data['decision'] === 'approve', $data['reason'] ?? null);
    }

    /** @return array{type: string, start_date: string, end_date: string, half_start: bool, half_end: bool, from_time: string|null, to_time: string|null, note: string|null, deputy_id: string|null} */
    public static function input(Request $request): array
    {
        $request->validate([
            'type' => ['required', Rule::in(array_keys(AbsenceRequest::TYPES))],
            'start_date' => ['required', 'date_format:Y-m-d', 'after:2000-01-01', 'before:2100-01-01'],
            'end_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:start_date', 'before:2100-01-01'],
            'half_start' => ['sometimes', 'boolean'],
            'half_end' => ['sometimes', 'boolean'],
            'from_time' => ['nullable', 'date_format:H:i'],
            'to_time' => ['nullable', 'date_format:H:i'],
            'note' => ['nullable', 'string', 'max:1000'],
            'deputy_id' => ['nullable', 'ulid'],
        ]);
        $start = $request->string('start_date')->toString();
        $request->validate(['end_date' => ['before_or_equal:'.CarbonImmutable::parse($start, 'UTC')->addDays(WorkCalendar::LONGEST - 1)->toDateString()]]);
        $note = trim($request->string('note')->toString());

        return [
            'type' => $request->string('type')->toString(),
            'start_date' => $start,
            'end_date' => $request->string('end_date')->toString(),
            'half_start' => $request->boolean('half_start'),
            'half_end' => $request->boolean('half_end'),
            'from_time' => $request->filled('from_time') ? $request->string('from_time')->toString() : null,
            'to_time' => $request->filled('to_time') ? $request->string('to_time')->toString() : null,
            'note' => $note === '' ? null : $note,
            'deputy_id' => $request->filled('deputy_id') ? $request->string('deputy_id')->lower()->toString() : null,
        ];
    }

    /** @return list<array<string, mixed>> absences of the user that touch the year, the latest first */
    public static function own(User $user, int $year, Absences $absences): array
    {
        $rows = AbsenceRequest::query()->where('user_id', $user->id)->whereDate('start_date', '<=', "{$year}-12-31")->whereDate('end_date', '>=', "{$year}-01-01")->orderByDesc('start_date')->orderByDesc('id')->get();
        $names = User::query()->whereIn('id', [...$rows->pluck('deputy_id'), ...$rows->pluck('decided_by')])->get()->keyBy('id');

        $alone = $rows->contains(fn (AbsenceRequest $r): bool => $r->status === 'approved') && $absences->decidesAlone($user);

        return array_values($rows->map(fn (AbsenceRequest $r): array => [
            ...self::row($r), 'type' => $r->type, 'status' => $r->status, 'note' => $r->note, 'decision_note' => $r->decision_note,
            'deputy' => $names->get($r->deputy_id ?? '')?->name, 'decided_by' => $names->get($r->decided_by ?? '')?->name, 'can_cancel' => $absences->mayCancel($user, $r, $alone), 'can_end_deputy' => $absences->hasDeputy($r),
        ])->all());
    }

    /** @return list<array<string, mixed>> */
    public static function waiting(User $user, Absences $absences, Conflicts $conflicts, Approvers $chosen): array
    {
        $rows = $absences->pendingFor($user)->orderBy('start_date')->orderBy('id')->limit(200)->get();
        $waitsFor = [];
        foreach ($rows as $r) {
            $first = $r->first_by === null ? $chosen->of($r->user_id) : [];
            // Somebody else was chosen for this person and has not answered yet.
            $waitsFor[$r->id] = $first === [] || in_array($user->id, $first, true) ? null : $first[0];
        }
        $names = User::query()->whereIn('id', [...$rows->pluck('user_id'), ...$rows->pluck('deputy_id'), ...$rows->pluck('first_by'), ...array_values($waitsFor)])->get()->keyBy('id');
        $left = [];

        return array_values($rows->map(function (AbsenceRequest $r) use ($user, $absences, $names, $conflicts, $waitsFor, &$left): array {
            $person = $names->get($r->user_id);
            $type = $absences->typeFor($user, $r);
            // Over New Year the year with less left, so nobody approves more than there is.
            $least = $type !== 'vacation' ? null : min(array_map(function (int $year) use ($r, $absences, &$left): array {
                $balance = $left[$r->user_id.$year] ??= $absences->balance($r->user_id, $year);

                return [$balance['left'], $balance['minutes']['left'] ?? 0];
            }, range($r->start_date->year, $r->end_date->year)));

            return [
                ...self::row($r), 'type' => $type, 'person' => $person->name ?? '', 'first_by' => $names->get($r->first_by ?? '')?->name, 'waits_for' => $names->get($waitsFor[$r->id] ?? '')?->name,
                'conflicts' => $person === null ? [] : $conflicts->of($user, $person, $r->start_date->toDateString(), $r->end_date->toDateString()),
                'deputy' => $names->get($r->deputy_id ?? '')?->name,
                'booked' => self::bookedDays($r),
                // The note can give the reason away: only with the type.
                'note' => $type === 'absent' ? null : $r->note,
                'left' => $least[0] ?? null,
                'left_minutes' => $least[1] ?? 0,
            ];
        })->all());
    }

    /** Whole days of the request on which time is booked already; half a day off may well have some. */
    private static function bookedDays(AbsenceRequest $r): int
    {
        // Nobody can look into time that the company does not keep.
        if ($r->minutes !== null || ! app(TenantModules::class)->isEnabled('timesheets')) {
            return 0;
        }
        [$from, $to] = [$r->start_date->toDateString(), $r->end_date->toDateString()];
        // Only days that cost leave: work on a weekend or a holiday is no clash.
        $days = array_intersect_key(app(WorkedTime::class)->minutesByDay($r->user_id, $from, $to), array_flip(app(WorkCalendar::class)->workingDays($r->user_id, $from, $to)));
        if ($r->half_start) {
            unset($days[$r->start_date->toDateString()]);
        }
        if ($r->half_end) {
            unset($days[$r->end_date->toDateString()]);
        }

        return count(array_filter($days, fn (int $minutes): bool => $minutes > 0));
    }

    /** @return array<string, mixed> */
    private static function row(AbsenceRequest $r): array
    {
        return ['id' => $r->id, 'start_date' => $r->start_date->toDateString(), 'end_date' => $r->end_date->toDateString(), 'half_start' => $r->half_start, 'half_end' => $r->half_end, 'halves' => $r->halves, 'from_time' => $r->from_time, 'to_time' => $r->to_time, 'minutes' => $r->minutes];
    }

    public static function year(Request $request, WorkCalendar $calendar): int
    {
        $year = $request->query('year');

        return is_string($year) && preg_match('/^20\d{2}\z/', $year) === 1 ? (int) $year : (int) substr($calendar->today(), 0, 4);
    }

    /** How many months the team calendar shows. */
    /** @return 1|3|12 */
    public static function months(mixed $view): int
    {
        return match ($view) {
            'year' => 12,
            'quarter' => 3,
            default => 1,
        };
    }

    /**
     * The project whose people the API shows; one the user may not choose is not there.
     *
     * @param  list<array{id: string, name: string}>  $projects
     */
    public static function project(Request $request, array $projects): ?string
    {
        $id = $request->query('project_id');
        if (! is_string($id) || $id === '') {
            return null;
        }
        abort_unless(in_array($id, array_column($projects, 'id'), true), 404);

        return $id;
    }

    /**
     * The department the API is asked for, of those offered; another one is not there.
     *
     * @param  list<array{id: string, name: string}>  $departments
     */
    public static function department(Request $request, array $departments): ?string
    {
        if (! $request->filled('department_id')) {
            return null;
        }

        return Departments::chosen($request->query('department_id'), $departments) ?? abort(404);
    }

    public static function month(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^20\d{2}-(0[1-9]|1[0-2])\z/', $value) === 1 ? $value : null;
    }

    public static function reason(Request $request): ?string
    {
        $reason = trim($request->string('reason')->toString());

        return $reason === '' ? null : $reason;
    }

    public static function ensureApprover(User $user): void
    {
        abort_unless(app(Absences::class)->decides($user), 403);
    }

    /** Somebody who may neither ask nor decide is refused before the id is looked up. */
    public static function ensureConcerned(User $user): void
    {
        abort_unless($user->can('absences.request') || app(Absences::class)->decides($user), 403);
    }

    /** @return array{request: bool, approve: bool, manage: bool, time: bool} pages the user may open */
    public static function tabs(User $user): array
    {
        return ['request' => $user->can('absences.request'), 'approve' => app(Absences::class)->decides($user), 'manage' => $user->can('absences.manage'), 'time' => $user->can('absences.request') && app(TenantModules::class)->isEnabled('timesheets'), 'overtime' => $user->can('absences.manage') && app(TenantModules::class)->isEnabled('timesheets') && app(TenantContext::class)->current()->country_code === 'US'];
    }
}
