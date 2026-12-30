<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\Controlling\Http;

use App\Api\ApiOperation;
use App\Http\Controllers\Controller;
use App\Licensing\EditionGate;
use App\Models\User;
use App\Modules\Edition;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Controlling\Domain\Cards;
use Modules\Controlling\Domain\MovingPeriod;
use Modules\Controlling\Domain\ReportDelivery;
use Modules\Controlling\Domain\ReportFile;
use Modules\Controlling\Domain\Reports;
use Modules\Controlling\Domain\ReportSchedule;
use Modules\Controlling\Domain\Schedules;
use Modules\Controlling\Domain\SharedDashboards;

/** Reports by mail at fixed times (S-1924). */
class ScheduleController extends Controller
{
    private const array FIELDS = [
        'report' => ['type' => 'string', 'enum' => Reports::KEYS], 'only_for' => ['type' => ['string', 'null'], 'description' => 'Only this one: "customer:<id>" or "project:<id>".'],
        'period' => ['type' => 'string', 'enum' => MovingPeriod::NAMES, 'description' => 'Counted from the day it is due.'], 'file_format' => ['type' => 'string', 'enum' => ['xlsx', 'pdf'], 'description' => 'Only for reports without cost, margin or people; the others are opened in the program.'],
        'every' => ['type' => 'string', 'enum' => Schedules::EVERY, 'description' => 'workday3 is the third working day of a month.'], 'weekday' => ['type' => ['integer', 'null'], 'description' => '1 Monday to 7 Sunday, for week.'], 'monthday' => ['type' => ['integer', 'null'], 'description' => '1 to 31, for month; the last day in a shorter one.'],
        'at_time' => ['type' => 'string', 'description' => 'HH:00 or HH:30 in the time of the company.'], 'send_empty' => ['type' => 'boolean', 'description' => 'Also a mail when nothing is in the period.'], 'people' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Accounts of the company; others than oneself need controlling.share.'],
    ];

    private const array SCHEDULE = ['type' => 'object', 'required' => ['id', 'report', 'only_for', 'period', 'file_format', 'every', 'weekday', 'monthday', 'at_time', 'send_empty', 'people', 'next_at', 'left_out', 'last'], 'properties' => [
        'id' => ['type' => 'string'], ...self::FIELDS, 'next_at' => ['type' => ['string', 'null'], 'format' => 'date-time'], 'left_out' => ['type' => 'integer', 'description' => 'People who get nothing now, as they may not open the report; never who.'],
        'last' => ['type' => ['object', 'null'], 'properties' => ['due_at' => ['type' => 'string', 'format' => 'date-time'], 'sent' => ['type' => 'integer'], 'in_app' => ['type' => 'integer', 'description' => 'Who got only the notice in the program, as mails are switched off.'], 'failed' => ['type' => 'integer']]],
    ]];

    private const array INPUT = ['type' => 'object', 'required' => ['report', 'period', 'file_format', 'every', 'at_time', 'send_empty', 'people'], 'properties' => self::FIELDS];

    private const array ID = ['type' => 'object', 'required' => ['id'], 'properties' => ['id' => ['type' => 'string']]];

    public function __construct(private readonly Schedules $schedules) {}

    public function index(Request $request, Reports $reports, Cards $cards, EditionGate $editions): Response
    {
        $user = $this->currentUser($request);

        return Inertia::render('Controlling::Schedules', [
            'schedules' => $this->listed($this->schedules->own($user)),
            // Only what is needed to decide: whose it was, and which report.
            'left' => $user->can('core.settings.manage') ? $this->schedules->left()->orderBy('created_at')->get()->map(fn (ReportSchedule $s): array => ['id' => $s->id, 'report' => $s->report, 'owner' => User::query()->find($s->owner_id)->name ?? ''])->values()->all() : [],
            'reports' => $reports->for($user), 'targets' => $cards->targets($user), 'periods' => MovingPeriod::NAMES, 'attached' => Schedules::ATTACHED,
            // Everybody, or oneself without the right to send to others.
            'people' => SharedDashboards::people()->when(! $user->can('controlling.share'), fn (Builder $q) => $q->whereKey($user->id))->orderBy('name')->orderBy('id')->get(['id', 'name'])->map(fn (User $u): array => ['id' => $u->id, 'name' => $u->name])->values()->all(),
            'me' => $user->id, 'mayChange' => $editions->allows(Edition::Business),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->keep($request, null);

        return back();
    }

    public function update(Request $request, string $schedule): RedirectResponse
    {
        $this->keep($request, $schedule);

        return back();
    }

    public function destroy(Request $request, string $schedule): RedirectResponse
    {
        $this->schedules->delete($schedule, $this->currentUser($request));

        return back();
    }

    public function takeOver(Request $request, string $schedule): RedirectResponse
    {
        $this->schedules->takeOver($schedule, $this->currentUser($request));

        return back();
    }

    #[ApiOperation(summary: 'The schedules of the token user for reports by mail.', scope: 'controlling:read', permission: 'controlling.view', response: ['type' => 'object', 'required' => ['data'], 'properties' => ['data' => ['type' => 'array', 'items' => self::SCHEDULE]]], tag: 'controlling')]
    public function apiIndex(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->listed($this->schedules->own($this->currentUser($request)))]);
    }

    #[ApiOperation(summary: 'Have a report sent by mail at fixed times, to each person with the own rights of that moment. Only to accounts of the company.', scope: 'controlling:write', permission: 'controlling.view', request: self::INPUT, response: self::ID, status: 201, tag: 'controlling', invalid: true)]
    public function apiStore(Request $request): JsonResponse
    {
        return response()->json(['id' => $this->keep($request, null)->id], 201);
    }

    #[ApiOperation(summary: 'Change an own schedule.', scope: 'controlling:write', permission: 'controlling.view', request: self::INPUT, response: self::ID, tag: 'controlling', notFound: true, invalid: true)]
    public function apiUpdate(Request $request, string $schedule): JsonResponse
    {
        return response()->json(['id' => $this->keep($request, $schedule)->id]);
    }

    #[ApiOperation(summary: 'Remove an own schedule, or with core.settings.manage and the scope core:admin one whose owner has left.', scope: 'controlling:write', permission: 'controlling.view', status: 204, tag: 'controlling', notFound: true)]
    public function apiDestroy(Request $request, string $schedule): JsonResponse
    {
        $this->schedules->delete($schedule, $this->currentUser($request));

        return response()->json(null, 204);
    }

    #[ApiOperation(summary: 'Take over a schedule whose owner has left; it goes on from the next time. Also needs controlling.view.', scope: 'core:admin', permission: 'core.settings.manage', status: 204, tag: 'controlling', notFound: true)]
    public function apiTakeOver(Request $request, string $schedule): JsonResponse
    {
        $this->schedules->takeOver($schedule, $this->currentUser($request));

        return response()->json(null, 204);
    }

    private function keep(Request $request, ?string $id): ReportSchedule
    {
        $data = $request->validate([
            'report' => ['required', Rule::in(Reports::KEYS)], 'only_for' => ['nullable', 'string', 'regex:/^(project|customer):[0-9a-z]{26}\z/'], 'period' => ['required', Rule::in(MovingPeriod::NAMES)],
            'file_format' => ['required', Rule::in(array_keys(ReportFile::FORMATS))], 'every' => ['required', Rule::in(Schedules::EVERY)],
            'weekday' => ['nullable', 'required_if:every,week', 'integer', 'between:1,7'], 'monthday' => ['nullable', 'required_if:every,month', 'integer', 'between:1,31'],
            'at_time' => ['required', 'string', 'regex:/^([01]\d|2[0-3]):[03]0\z/'], 'send_empty' => ['required', 'boolean'],
            'people' => ['required', 'list', 'max:'.Schedules::PEOPLE], 'people.*' => ['string', 'max:26'],
        ]);
        /** @var list<string> $people */
        $people = $data['people'];

        return $this->schedules->save($this->currentUser($request), $id, [
            'report' => $request->string('report')->toString(), 'only_for' => $request->string('only_for')->toString() ?: null, 'period' => $request->string('period')->toString(), 'file_format' => $request->string('file_format')->toString(),
            'every' => $request->string('every')->toString(), 'weekday' => $request->filled('weekday') ? $request->integer('weekday') : null, 'monthday' => $request->filled('monthday') ? $request->integer('monthday') : null,
            'at_time' => $request->string('at_time')->toString(), 'send_empty' => $request->boolean('send_empty'), 'people' => array_map(strtolower(...), $people),
        ]);
    }

    /**
     * @param  Builder<ReportSchedule>  $schedules
     * @return list<array<string, mixed>>
     */
    private function listed(Builder $schedules): array
    {
        return array_values($schedules->orderBy('created_at')->orderBy('id')->get()->map(function (ReportSchedule $s): array {
            $last = ReportDelivery::query()->where('schedule_id', $s->id)->orderByDesc('due_at')->first();
            $then = ReportDelivery::query()->where('schedule_id', $s->id)->where('due_at', $last?->due_at)->pluck('status');

            return [
                ...$s->only(['id', 'report', 'only_for', 'period', 'file_format', 'every', 'weekday', 'monthday', 'at_time', 'send_empty']),
                'people' => $this->schedules->people($s), 'next_at' => $s->next_at?->toIso8601ZuluString(), 'left_out' => $this->schedules->leftOut($s),
                'last' => $last === null ? null : ['due_at' => $last->due_at->toIso8601ZuluString(), 'sent' => $then->filter(fn (mixed $status): bool => $status === 'sent')->count(), 'in_app' => $then->filter(fn (mixed $status): bool => $status === 'in_app')->count(), 'failed' => $then->filter(fn (mixed $status): bool => $status === 'failed')->count()],
            ];
        })->all());
    }
}
