<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Timesheets\Http;

use App\Api\ApiOperation;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Projects\Contracts\ProjectDirectory;
use Modules\Timesheets\Domain\RecurringBookings;

class RecurringBookingApiController extends Controller
{
    private const array DATE = ['type' => 'string', 'format' => 'date'];

    private const array INPUT = ['type' => 'object', 'required' => ['work_package_id', 'days', 'minutes', 'valid_from'], 'properties' => ['work_package_id' => ['type' => 'string'], 'job_role_id' => ['type' => ['string', 'null'], 'description' => 'For a person with several jobs in the project; left out, the main one at the time of booking.'], 'days' => ['type' => 'array', 'items' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 7], 'description' => 'Monday is 1'], 'minutes' => ['type' => 'integer'], 'description' => ['type' => ['string', 'null']], 'valid_from' => self::DATE, 'valid_to' => ['type' => ['string', 'null'], 'format' => 'date']]];

    private const array RULE = ['type' => 'object', 'required' => ['id', 'work_package_id', 'days', 'minutes', 'valid_from'], 'properties' => ['id' => ['type' => 'string'], 'package' => ['type' => 'string'], 'work_package_id' => ['type' => 'string'], 'job_role_id' => ['type' => ['string', 'null']], 'role' => ['type' => ['string', 'null']], 'role_gone' => ['type' => 'boolean', 'description' => 'The person no longer has the role in the project: nothing is booked until the recurring booking is made again with another one.'], 'role_off' => ['type' => 'boolean', 'description' => 'Job roles are switched off at the moment: nothing is booked, and the recurring booking books again once they are switched on. Then role_gone says nothing.'], 'days' => ['type' => 'array', 'items' => ['type' => 'integer']], 'minutes' => ['type' => 'integer'], 'description' => ['type' => ['string', 'null']], 'valid_from' => self::DATE, 'valid_to' => ['type' => ['string', 'null']]]];

    private const array PROPOSAL = ['type' => 'object', 'required' => ['rule_id', 'date', 'work_package_id', 'minutes'], 'properties' => ['rule_id' => ['type' => 'string'], 'date' => self::DATE, 'work_package_id' => ['type' => 'string'], 'job_role_id' => ['type' => ['string', 'null']], 'role' => ['type' => ['string', 'null']], 'role_gone' => ['type' => 'boolean', 'description' => 'The person no longer has the role in the project: nothing is booked until the recurring booking is made again with another one.'], 'role_off' => ['type' => 'boolean', 'description' => 'Job roles are switched off at the moment: nothing is booked, and the recurring booking books again once they are switched on. Then role_gone says nothing.'], 'package' => ['type' => 'string'], 'project' => ['type' => 'string'], 'minutes' => ['type' => 'integer'], 'description' => ['type' => ['string', 'null']]]];

    #[ApiOperation(summary: 'Recurring bookings of the token user, and the days of the last two weeks they propose.', scope: 'timesheets:read', permission: 'timesheets.view', response: ['type' => 'object', 'required' => ['rules', 'proposals'], 'properties' => ['rules' => ['type' => 'array', 'items' => self::RULE], 'proposals' => ['type' => 'array', 'items' => self::PROPOSAL]]], tag: 'timesheets')]
    public function index(Request $request, RecurringBookings $recurring, ProjectDirectory $projects): JsonResponse
    {
        $user = $this->currentUser($request);
        $rules = $recurring->rules($user);

        return response()->json(['rules' => RecurringBookingController::rules($rules, $projects, $recurring->jobs($rules)), 'proposals' => $recurring->proposals($user)]);
    }

    #[ApiOperation(summary: 'A new recurring booking of the token user. It proposes time and books nothing by itself.', scope: 'timesheets:write', permission: 'timesheets.book', response: ['type' => 'object', 'required' => ['id'], 'properties' => ['id' => ['type' => 'string']]], status: 201, request: self::INPUT, tag: 'timesheets')]
    public function store(Request $request, RecurringBookings $recurring): JsonResponse
    {
        return response()->json(['id' => $recurring->add($this->currentUser($request), RecurringBookingController::input($request))->id], 201);
    }

    #[ApiOperation(summary: 'Delete a recurring booking of the token user. Booked time stays.', scope: 'timesheets:write', permission: 'timesheets.book', response: ['type' => 'object', 'required' => ['deleted'], 'properties' => ['deleted' => ['type' => 'boolean']]], tag: 'timesheets', notFound: true)]
    public function destroy(Request $request, string $rule, RecurringBookings $recurring): JsonResponse
    {
        $recurring->remove($this->currentUser($request), $rule);

        return response()->json(['deleted' => true]);
    }

    #[ApiOperation(summary: 'Book the chosen proposals as drafts ("book": true) or drop them. What is no longer proposed is skipped.', scope: 'timesheets:write', permission: 'timesheets.book', response: ['type' => 'object', 'required' => ['count'], 'properties' => ['count' => ['type' => 'integer']]], request: ['type' => 'object', 'required' => ['items', 'book'], 'properties' => ['items' => ['type' => 'array', 'items' => ['type' => 'object', 'required' => ['rule_id', 'date'], 'properties' => ['rule_id' => ['type' => 'string'], 'date' => self::DATE]]], 'book' => ['type' => 'boolean']]], tag: 'timesheets')]
    public function answer(Request $request, RecurringBookings $recurring): JsonResponse
    {
        return response()->json(['count' => $recurring->answer($this->currentUser($request), ...RecurringBookingController::answers($request))]);
    }
}
