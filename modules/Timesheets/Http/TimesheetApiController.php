<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Timesheets\Http;

use App\Ai\Gateway;
use App\Api\ApiOperation;
use App\Http\Controllers\Controller;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Timesheets\Contracts\DayHints;
use Modules\Timesheets\Domain\TimeEntry;
use Modules\Timesheets\Domain\Timers;
use Modules\Timesheets\Domain\Timesheets;

class TimesheetApiController extends Controller
{
    private const array ENTRY = [
        'type' => 'object',
        'required' => ['id', 'date', 'work_package_id', 'duration_minutes', 'billable_minutes', 'status'],
        'properties' => ['id' => ['type' => 'string'], 'date' => ['type' => 'string', 'format' => 'date'], 'work_package_id' => ['type' => 'string'], 'job_role_id' => ['type' => ['string', 'null']], 'duration_minutes' => ['type' => 'integer'], 'billable_minutes' => ['type' => 'integer'], 'description' => ['type' => ['string', 'null']], 'status' => ['type' => 'string']],
    ];

    #[ApiOperation(summary: 'Time entries of the token user between two dates ("from", "to", at most 93 days).', scope: 'timesheets:read', permission: 'timesheets.view', response: ['type' => 'object', 'required' => ['data'], 'properties' => ['data' => ['type' => 'array', 'items' => self::ENTRY]]], tag: 'timesheets')]
    public function index(Request $request): JsonResponse
    {
        $request->validate(['from' => ['required', 'date_format:Y-m-d'], 'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from']]);
        $last = CarbonImmutable::parse($request->string('from')->toString(), 'UTC')->addDays(93)->toDateString();
        $request->validate(['to' => ["before_or_equal:{$last}"]]);
        $entries = TimeEntry::query()->where('user_id', $this->currentUser($request)->id)
            ->whereDate('work_date', '>=', $request->string('from')->toString())->whereDate('work_date', '<=', $request->string('to')->toString())->orderBy('work_date')->orderBy('id')->get();

        return response()->json(['data' => $entries->map($this->row(...))->all()]);
    }

    #[ApiOperation(
        summary: 'Set the time of one work package on one day; 0 minutes empty it. Submitted and approved time stays.',
        scope: 'timesheets:write',
        permission: 'timesheets.book',
        response: ['type' => 'object', 'required' => ['entry'], 'properties' => ['entry' => ['type' => ['object', 'null']]]],
        request: ['type' => 'object', 'required' => ['work_package_id', 'date', 'minutes'], 'properties' => ['work_package_id' => ['type' => 'string'], 'date' => ['type' => 'string', 'format' => 'date'], 'minutes' => ['type' => 'integer'], 'description' => ['type' => ['string', 'null']], 'job_role_id' => ['type' => ['string', 'null'], 'description' => 'For a person with several jobs in the project; left out, the main one.']]],
        tag: 'timesheets',
    )]
    public function book(Request $request, Timesheets $timesheets): JsonResponse
    {
        $entry = $timesheets->book($this->currentUser($request), ...TimesheetController::cell($request));

        return response()->json(['entry' => $entry === null ? null : $this->row($entry)]);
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
}
