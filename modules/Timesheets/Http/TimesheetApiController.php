<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Timesheets\Http;

use App\Ai\Gateway;
use App\Api\ApiOperation;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Timesheets\Contracts\DayHints;
use Modules\Timesheets\Contracts\TaskTimes;
use Modules\Timesheets\Domain\TimeEntry;
use Modules\Timesheets\Domain\TimePeriod;
use Modules\Timesheets\Domain\Timers;
use Modules\Timesheets\Domain\Timesheets;

class TimesheetApiController extends Controller
{
    private const array ENTRY = [
        'type' => 'object',
        'required' => ['id', 'date', 'work_package_id', 'duration_minutes', 'billable_minutes', 'status'],
        'properties' => ['id' => ['type' => 'string'], 'date' => ['type' => 'string', 'format' => 'date'], 'work_package_id' => ['type' => 'string'], 'job_role_id' => ['type' => ['string', 'null']], 'duration_minutes' => ['type' => 'integer'], 'billable_minutes' => ['type' => 'integer'], 'description' => ['type' => ['string', 'null']], 'status' => ['type' => 'string']],
    ];

    private const array OF_MONTH = [
        ...self::ENTRY,
        'required' => ['id', 'date', 'user_id', 'person', 'project_id', 'work_package_id', 'duration_minutes', 'billable_minutes', 'status', 'corrects_id'],
        'properties' => [...self::ENTRY['properties'], 'user_id' => ['type' => 'string'], 'person' => ['type' => 'string'], 'project_id' => ['type' => 'string'], 'corrects_id' => ['type' => ['string', 'null'], 'description' => 'The approved entry a correction belongs to.'], 'correction_reason' => ['type' => ['string', 'null']]],
    ];

    private const array WAITING = [
        ...self::ENTRY,
        'required' => ['id', 'date', 'user_id', 'person', 'project_id', 'work_package_id', 'duration_minutes', 'billable_minutes', 'status'],
        'properties' => [...self::ENTRY['properties'], 'user_id' => ['type' => 'string'], 'person' => ['type' => 'string'], 'project_id' => ['type' => 'string'], 'for' => ['type' => ['object', 'null'], 'description' => 'Whose deputy the token user is for this entry (S-1844); null when they decide by their own right.', 'properties' => ['id' => ['type' => 'string'], 'name' => ['type' => 'string']]]],
    ];

    #[ApiOperation(summary: 'Time entries of the token user between two dates ("from", "to", at most 93 days); with the scope work:read also the part of each on tasks.', scope: 'timesheets:read', permission: 'timesheets.view', response: ['type' => 'object', 'required' => ['data'], 'properties' => ['data' => ['type' => 'array', 'items' => [...self::ENTRY, 'properties' => [...self::ENTRY['properties'], 'tasks' => ['type' => 'array', 'description' => 'Key and title are null where you do not see the task any more.', 'items' => ['type' => 'object', 'required' => ['issue_id', 'minutes'], 'properties' => ['issue_id' => ['type' => 'string'], 'key' => ['type' => ['string', 'null']], 'title' => ['type' => ['string', 'null']], 'minutes' => ['type' => 'integer'], 'note' => ['type' => ['string', 'null']]]]]]]]]], tag: 'timesheets')]
    public function index(Request $request, TaskTimes $tasks): JsonResponse
    {
        $request->validate(['from' => ['required', 'date_format:Y-m-d'], 'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from']]);
        $last = CarbonImmutable::parse($request->string('from')->toString(), 'UTC')->addDays(93)->toDateString();
        $request->validate(['to' => ["before_or_equal:{$last}"]]);
        $entries = TimeEntry::query()->where('user_id', $this->currentUser($request)->id)
            ->whereDate('work_date', '>=', $request->string('from')->toString())->whereDate('work_date', '<=', $request->string('to')->toString())->orderBy('work_date')->orderBy('id')->get();

        // Tasks have names of their own: only for an app that may read them (S-1842).
        $user = $this->currentUser($request);
        $onTasks = [];
        foreach (($user->tokenCan('work:read') ? $tasks->of($user, array_values($entries->map(fn (TimeEntry $e): string => $e->id)->all())) : null) ?? [] as $time) {
            $onTasks[$time['entry_id']][] = ['issue_id' => $time['issue_id'], 'key' => $time['key'], 'title' => $time['title'], 'minutes' => $time['minutes'], 'note' => $time['note']];
        }

        return response()->json(['data' => $entries->map(fn (TimeEntry $e): array => [...$this->row($e), ...(isset($onTasks[$e->id]) ? ['tasks' => $onTasks[$e->id]] : [])])->all()]);
    }

    #[ApiOperation(
        summary: 'Set the time of one work package on one day; 0 minutes empty it, less than its tasks have is refused. With "issue_id" (scope work:write as well) the time of a task you see, and the work package changes by the difference. With "add" the minutes come on top of what is there, and the "undo" of the answer, sent to this address, takes them back. Submitted and approved time stays.',
        scope: 'timesheets:write',
        permission: 'timesheets.book',
        response: ['type' => 'object', 'required' => ['entry'], 'properties' => ['entry' => ['type' => ['object', 'null']], 'undo' => ['type' => 'object', 'description' => 'Only after "add".', 'properties' => ['take_from' => ['type' => 'string'], 'minutes' => ['type' => 'integer'], 'description' => ['type' => ['string', 'null']]]]]],
        request: ['type' => 'object', 'required' => ['minutes'], 'description' => 'work_package_id and date are needed too, except with take_from.', 'properties' => ['add' => ['type' => 'boolean', 'default' => false], 'take_from' => ['type' => 'string', 'description' => 'The entry time was added to: minutes and description of the "undo" of that answer.'], 'work_package_id' => ['type' => 'string'], 'date' => ['type' => 'string', 'format' => 'date'], 'minutes' => ['type' => 'integer'], 'description' => ['type' => ['string', 'null'], 'description' => 'With issue_id the note on the task, at most 500 characters; left out, it stays, and where the task has several notes that day they all stay.'], 'issue_id' => ['type' => ['string', 'null'], 'description' => 'A task whose time counts at this work package.'], 'without_task' => ['type' => 'boolean', 'description' => 'The minutes are the time that is on no task: what the tasks have is added.'], 'job_role_id' => ['type' => ['string', 'null'], 'description' => 'For a person with several jobs in the project; left out, the main one.']]],
        tag: 'timesheets',
    )]
    public function book(Request $request, Timesheets $timesheets): JsonResponse
    {
        // Time on a task is written on the task too, as over its own address.
        abort_if($request->filled('issue_id') && ! $this->currentUser($request)->tokenCan('work:write'), 403);
        [$entry, $undo] = TimesheetController::changed($request, $timesheets, $this->currentUser($request));

        return response()->json(['entry' => $entry === null ? null : $this->row($entry), ...$undo]);
    }

    #[ApiOperation(
        summary: 'Add time entered without a network to what is booked on that day. "key" is an id the device gives it; the same key is booked once.',
        scope: 'timesheets:write',
        permission: 'timesheets.book',
        response: ['booked' => 'boolean'],
        request: ['type' => 'object', 'required' => ['key', 'work_package_id', 'date', 'minutes'], 'properties' => ['key' => ['type' => 'string', 'format' => 'uuid'], 'work_package_id' => ['type' => 'string'], 'date' => ['type' => 'string', 'format' => 'date'], 'minutes' => ['type' => 'integer', 'minimum' => 1], 'description' => ['type' => ['string', 'null']], 'job_role_id' => ['type' => ['string', 'null']]]],
        tag: 'timesheets',
    )]
    public function capture(Request $request, Timesheets $timesheets): JsonResponse
    {
        OfflineController::keep($request, $timesheets, $this->currentUser($request));

        return response()->json(['booked' => true]);
    }

    #[ApiOperation(
        summary: 'Start the timer of the token user on a work package it may book today. A running timer is stopped and booked first; there is only one.',
        scope: 'timesheets:write',
        permission: 'timesheets.book',
        response: ['type' => 'object', 'required' => ['timer'], 'properties' => ['timer' => ['type' => 'object', 'required' => ['work_package_id', 'started_at'], 'properties' => ['work_package_id' => ['type' => 'string'], 'started_at' => ['type' => 'string', 'format' => 'date-time']]]]],
        request: ['type' => 'object', 'required' => ['work_package_id'], 'properties' => ['work_package_id' => ['type' => 'string'], 'job_role_id' => ['type' => ['string', 'null']]]],
        tag: 'timesheets',
    )]
    public function startTimer(Request $request, Timers $timers): JsonResponse
    {
        $request->validate(['work_package_id' => ['required', 'ulid'], 'job_role_id' => ['nullable', 'ulid']]);
        $timer = $timers->start($this->currentUser($request), $request->string('work_package_id')->lower()->toString(), $request->filled('job_role_id') ? $request->string('job_role_id')->lower()->toString() : null);

        return response()->json(['timer' => ['work_package_id' => $timer->work_package_id, 'started_at' => $timer->started_at->toIso8601ZuluString()]]);
    }

    #[ApiOperation(
        summary: 'Discard the running timer of the token user without booking its time. Without a running timer nothing changes.',
        scope: 'timesheets:write',
        permission: 'timesheets.book',
        response: ['type' => 'object', 'required' => ['discarded'], 'properties' => ['discarded' => ['type' => 'boolean']]],
        tag: 'timesheets',
    )]
    public function discardTimer(Request $request, Timers $timers): JsonResponse
    {
        $user = $this->currentUser($request);
        $running = $timers->running($user) !== null;
        $timers->discard($user);

        return response()->json(['discarded' => $running]);
    }

    #[ApiOperation(
        summary: 'Stop the timer of the token user and book its time as drafts, per local day. "ended_at" (local time of the user, YYYY-MM-DDTHH:MM, between the start and now) ends a forgotten timer earlier. Without a running timer nothing is booked.',
        scope: 'timesheets:write',
        permission: 'timesheets.book',
        response: ['type' => 'object', 'required' => ['minutes'], 'properties' => ['minutes' => ['type' => 'integer']]],
        request: ['type' => 'object', 'properties' => ['description' => ['type' => ['string', 'null']], 'ended_at' => ['type' => ['string', 'null']]]],
        tag: 'timesheets',
    )]
    public function stopTimer(Request $request, Timers $timers): JsonResponse
    {
        return response()->json(['minutes' => TimerController::stopTimer($request, $timers)]);
    }

    /** @return array<string, mixed> */
    private function row(TimeEntry $entry): array
    {
        return [...$entry->only(['id', 'work_package_id', 'job_role_id', 'duration_minutes', 'billable_minutes', 'description', 'status']), 'date' => $entry->work_date->toDateString()];
    }

    #[ApiOperation(summary: 'What the owner of the token did on a day ("date") and has not booked: proposals for descriptions, without hours', scope: 'timesheets:read', permission: 'timesheets.book', response: ['data' => [['work_package_id' => 'string', 'text' => 'string']]], tag: 'timesheets')]
    public function hints(Request $request, DayHints $hints): JsonResponse
    {
        $request->validate(['date' => ['required', 'date_format:Y-m-d', 'after:2000-01-01', 'before:2100-01-01']]);

        return response()->json(['data' => $hints->of($this->currentUser($request), $request->string('date')->toString())]);
    }

    #[ApiOperation(summary: 'Propose a clearer description of the work with AI; nothing is saved', scope: 'timesheets:write', permission: 'timesheets.book', response: ['request' => 'string', 'text' => 'string'], request: ['text' => 'string'], tag: 'timesheets')]
    public function improve(Request $request, Gateway $gateway): JsonResponse
    {
        return response()->json(TimesheetController::clearer($request, $gateway, $this->currentUser($request)));
    }

    #[ApiOperation(
        summary: 'Hand in the drafts and returned entries of the token user between two dates ("from", "to", at most 93 days), for example a month. All of them or none: a closed month or a missing description refuses the whole. In a company of one person that approves its own time they are approved at once.',
        scope: 'timesheets:write',
        permission: 'timesheets.book',
        response: ['type' => 'object', 'required' => ['submitted'], 'properties' => ['submitted' => ['type' => 'integer', 'description' => 'How many entries were handed in']]],
        request: ['type' => 'object', 'required' => ['from', 'to'], 'properties' => ['from' => ['type' => 'string', 'format' => 'date'], 'to' => ['type' => 'string', 'format' => 'date']]],
        tag: 'timesheets',
    )]
    public function submit(Request $request, Timesheets $timesheets): JsonResponse
    {
        return response()->json(['submitted' => $timesheets->submitBetween($this->currentUser($request), ...self::period($request))]);
    }

    #[ApiOperation(
        summary: 'Submitted time the token user may decide on, at most 500 entries, of one person ("user_id") or month ("month", YYYY-MM) if you like. "left" says how many more there are.',
        scope: 'timesheets:approve',
        response: ['type' => 'object', 'required' => ['data', 'left', 'seen'], 'properties' => ['data' => ['type' => 'array', 'items' => self::WAITING], 'seen' => ['type' => 'string', 'format' => 'date-time', 'description' => 'To be sent back with a decision.'], 'left' => ['type' => 'integer']]],
        tag: 'timesheets',
    )]
    public function approvals(Request $request, Timesheets $timesheets): JsonResponse
    {
        $user = $this->currentUser($request);
        abort_unless($timesheets->decides($user), 403);
        $request->validate(['user_id' => ['nullable', 'ulid'], 'month' => ['nullable', 'date_format:Y-m', 'after:2000-01', 'before:2100-01']]);
        $seen = now()->toIso8601String();
        [$entries, $left] = ApprovalController::waiting($timesheets, $user, $request->filled('user_id') ? $request->string('user_id')->lower()->toString() : null, $request->filled('month') ? $request->string('month')->toString() : null);
        $names = User::query()->whereIn('id', $entries->pluck('user_id')->unique()->values())->pluck('name', 'id');

        $for = array_map(fn (User $u): array => ['id' => $u->id, 'name' => $u->name], $timesheets->decidesFor($user, array_values($entries->map(fn (TimeEntry $e): string => $e->id)->all())));

        return response()->json(['data' => $entries->map(fn (TimeEntry $e): array => [...$this->row($e), 'project_id' => $e->project_id, 'user_id' => $e->user_id, 'person' => $names[$e->user_id] ?? '', 'for' => $for[$e->id] ?? null])->all(), 'left' => $left, 'seen' => $seen]);
    }

    #[ApiOperation(
        summary: 'Approve submitted entries, or return them with a reason. Ids the token user does not decide on are skipped, and with "seen", the time the list was read, entries handed in again since.',
        scope: 'timesheets:approve',
        response: ['type' => 'object', 'required' => ['decided'], 'properties' => ['decided' => ['type' => 'integer']]],
        request: ['type' => 'object', 'required' => ['ids', 'decision'], 'properties' => ['ids' => ['type' => 'array', 'items' => ['type' => 'string'], 'maxItems' => ApprovalController::SHOWN], 'decision' => ['type' => 'string', 'enum' => ['approve', 'reject']], 'reason' => ['type' => ['string', 'null'], 'maxLength' => 500], 'seen' => ['type' => ['string', 'null'], 'format' => 'date-time']]],
        tag: 'timesheets',
    )]
    public function decide(Request $request, Timesheets $timesheets): JsonResponse
    {
        return response()->json(['decided' => ApprovalController::decided($request, $timesheets, $this->currentUser($request))]);
    }

    #[ApiOperation(
        summary: 'A month of the company, by default this one ("month", such as 2027-01): whether it is closed, how many entries are not approved, and all entries of all people, 200 on a page.',
        scope: 'timesheets:approve',
        permission: 'timesheets.lock_period',
        response: ['type' => 'object', 'required' => ['month', 'locked', 'unapproved', 'data', 'page', 'pages'], 'properties' => ['month' => ['type' => 'string'], 'locked' => ['type' => 'boolean'], 'unapproved' => ['type' => 'integer'], 'data' => ['type' => 'array', 'items' => self::OF_MONTH], 'page' => ['type' => 'integer'], 'pages' => ['type' => 'integer']]],
        tag: 'timesheets',
        invalid: true,
    )]
    public function month(Request $request, TenantContext $tenant): JsonResponse
    {
        // The page shows this month when the address is wrong; a program has to hear of it (finance review of 0.31, M2).
        $request->validate(['month' => ['nullable', 'string', 'regex:/^20\d{2}-(0[1-9]|1[0-2])\z/']]);
        [$start, $page, $unapproved] = PeriodController::month($request, $tenant);
        $names = User::query()->whereIn('id', $page->getCollection()->pluck('user_id')->unique()->values())->pluck('name', 'id');

        return response()->json([
            'month' => $start->format('Y-m'), 'locked' => TimePeriod::isLocked($start->toDateString()), 'unapproved' => $unapproved,
            'data' => $page->getCollection()->map(fn (TimeEntry $e): array => [...$this->row($e), 'project_id' => $e->project_id, 'user_id' => $e->user_id, 'person' => $names[$e->user_id] ?? '', 'corrects_id' => $e->corrects_id, 'correction_reason' => $e->correction_reason])->all(),
            'page' => $page->currentPage(), 'pages' => $page->lastPage(),
        ]);
    }

    #[ApiOperation(
        summary: 'Close a month, so nobody books or corrects time in it any more, or open it again with a reason.',
        scope: 'timesheets:approve',
        permission: 'timesheets.lock_period',
        response: ['type' => 'object', 'required' => ['month', 'locked', 'unapproved'], 'properties' => ['month' => ['type' => 'string'], 'locked' => ['type' => 'boolean'], 'unapproved' => ['type' => 'integer', 'description' => 'Entries of the month that are not approved: while it is closed, nobody can approve them.']]],
        request: ['type' => 'object', 'required' => ['month', 'locked'], 'properties' => ['month' => ['type' => 'string', 'description' => 'Such as 2027-01'], 'locked' => ['type' => 'boolean'], 'reason' => ['type' => ['string', 'null'], 'maxLength' => 500, 'description' => 'Required to open it.']]],
        tag: 'timesheets',
    )]
    public function lock(Request $request, Timesheets $timesheets): JsonResponse
    {
        $month = PeriodController::lock($request, $timesheets, $this->currentUser($request));

        return response()->json(['month' => $month, 'locked' => $request->boolean('locked'), 'unapproved' => PeriodController::unapproved($month)]);
    }

    #[ApiOperation(
        summary: 'Correct approved time of somebody else. "minutes" is what it should be in all; the difference becomes an entry of its own, and the approved one stays.',
        scope: 'timesheets:approve',
        permission: 'timesheets.correct',
        response: ['type' => 'object', 'required' => ['id', 'minutes', 'billable_minutes'], 'properties' => ['id' => ['type' => 'string'], 'minutes' => ['type' => 'integer', 'description' => 'The difference as worked.'], 'billable_minutes' => ['type' => 'integer', 'description' => 'The difference as billed, after rounding: another number than "minutes".']]],
        status: 201,
        request: ['type' => 'object', 'required' => ['minutes', 'reason'], 'properties' => ['minutes' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 1560], 'reason' => ['type' => 'string', 'maxLength' => 500]]],
        tag: 'timesheets',
    )]
    public function correct(Request $request, string $entry, Timesheets $timesheets): JsonResponse
    {
        $correction = PeriodController::correction($request, $entry, $timesheets, $this->currentUser($request));

        return response()->json(['id' => $correction->id, 'minutes' => $correction->duration_minutes, 'billable_minutes' => $correction->billable_minutes], 201);
    }

    /** @return array{from: string, to: string} */
    private static function period(Request $request): array
    {
        $request->validate(['from' => ['required', 'date_format:Y-m-d', 'after:2000-01-01', 'before:2100-01-01'], 'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from']]);
        $last = CarbonImmutable::parse($request->string('from')->toString(), 'UTC')->addDays(93)->toDateString();
        $request->validate(['to' => ["before_or_equal:{$last}"]]);

        return ['from' => $request->string('from')->toString(), 'to' => $request->string('to')->toString()];
    }
}
