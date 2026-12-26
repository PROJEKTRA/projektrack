<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Absences\Http;

use App\Api\ApiOperation;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\TenantModules;
use App\Users\Departments;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Absences\Domain\WorkCalendar;
use Modules\Absences\Domain\WorkingTimes;

class WorkingTimeApiController extends Controller
{
    private const array DATE = ['type' => 'string', 'format' => 'date'];

    private const array MINUTES = ['type' => 'array', 'items' => ['type' => 'integer'], 'minItems' => 7, 'maxItems' => 7, 'description' => 'Monday to Sunday'];

    private const array FIGURES = ['type' => 'object', 'required' => ['before', 'balance', 'months', 'times', 'usual', 'adjustments'], 'properties' => [
        'before' => ['type' => 'integer'], 'balance' => ['type' => 'integer'],
        'months' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['month' => ['type' => 'string'], 'target' => ['type' => 'integer'], 'worked' => ['type' => 'integer'], 'absent' => ['type' => 'integer'], 'adjusted' => ['type' => 'integer'], 'balance' => ['type' => 'integer']]]],
        'times' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['valid_from' => self::DATE, 'minutes' => self::MINUTES]]],
        'usual' => ['type' => 'array', 'description' => 'The usual week of the company, as far as it counts for the person', 'items' => ['type' => 'object', 'properties' => ['valid_from' => self::DATE, 'minutes' => self::MINUTES]]],
        'adjustments' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['id' => ['type' => 'string'], 'day' => self::DATE, 'minutes' => ['type' => 'integer'], 'reason' => ['type' => 'string']]]],
    ]];

    #[ApiOperation(summary: 'Target and booked minutes of a year ("year", default this one) up to yesterday with the running overtime balance, of the token user or, with absences.manage, of a "person".', scope: 'absences:read', permission: 'absences.request', response: self::FIGURES, tag: 'absences')]
    public function index(Request $request, WorkingTimes $times, WorkCalendar $calendar): JsonResponse
    {
        return response()->json(WorkingTimeController::figures(WorkingTimeController::person($request, $this->currentUser($request)), AbsenceController::year($request, $calendar), $times));
    }

    #[ApiOperation(summary: 'The people of a department, 50 on a page ("page"), with the minutes of a year ("year", default this one) up to yesterday; "balance" is the overtime since the first working time, "before" that of the years before, "since" the first day hours to work are counted for (null: none), "until" the last day of somebody who left. The people are those of today. "department_id" is needed.', scope: 'absences:read', permission: 'absences.manage', response: ['type' => 'object', 'required' => ['people', 'page', 'pages'], 'properties' => ['people' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['id' => ['type' => 'string'], 'name' => ['type' => 'string'], 'active' => ['type' => 'boolean'], 'until' => ['type' => ['string', 'null'], 'format' => 'date'], 'since' => ['type' => ['string', 'null'], 'format' => 'date'], 'before' => ['type' => 'integer'], 'target' => ['type' => 'integer'], 'worked' => ['type' => 'integer'], 'absent' => ['type' => 'integer'], 'adjusted' => ['type' => 'integer'], 'balance' => ['type' => 'integer']]]], 'page' => ['type' => 'integer'], 'pages' => ['type' => 'integer']]], notFound: true, tag: 'absences')]
    public function department(Request $request, WorkingTimes $times, WorkCalendar $calendar, Departments $departments): JsonResponse
    {
        abort_unless(app(TenantModules::class)->isEnabled('timesheets'), 404);

        return response()->json(WorkingTimeController::ofDepartment(AbsenceController::department($request, $departments->of(WorkingTimeController::people(...))) ?? abort(404), AbsenceController::year($request, $calendar), $times));
    }

    #[ApiOperation(summary: 'Set the working time of a person from a day on, in minutes from Monday to Sunday.', scope: 'absences:write', permission: 'absences.manage', response: ['type' => 'object', 'required' => ['id'], 'properties' => ['id' => ['type' => 'string']]], request: ['type' => 'object', 'required' => ['valid_from', 'minutes'], 'properties' => ['valid_from' => self::DATE, 'minutes' => self::MINUTES]], tag: 'absences')]
    public function update(Request $request, string $person, WorkingTimes $times): JsonResponse
    {
        return response()->json(['id' => WorkingTimeController::set($request, User::query()->whereNull('anonymized_at')->findOrFail($person), $this->currentUser($request), $times)->id]);
    }

    #[ApiOperation(summary: 'Add overtime to a person or take it away (negative minutes), with a reason. It stays; a mistake gets an entry the other way round.', scope: 'absences:write', permission: 'absences.manage', response: ['type' => 'object', 'required' => ['id'], 'properties' => ['id' => ['type' => 'string']]], status: 201, request: ['type' => 'object', 'required' => ['day', 'minutes', 'reason'], 'properties' => ['day' => self::DATE, 'minutes' => ['type' => 'integer'], 'reason' => ['type' => 'string', 'maxLength' => 500]]], tag: 'absences')]
    public function adjust(Request $request, string $person, WorkingTimes $times): JsonResponse
    {
        return response()->json(['id' => WorkingTimeController::addAdjustment($request, User::query()->whereNull('anonymized_at')->findOrFail($person), $this->currentUser($request), $times)->id], 201);
    }
}
