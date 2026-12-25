<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Absences\Http;

use App\Api\ApiOperation;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Absences\Domain\Holidays;
use Modules\Absences\Domain\UsualTimes;
use Modules\Absences\Domain\UsualWeek;
use Modules\Absences\Domain\WorkCalendar;

class UsualTimesApiController extends Controller
{
    private const array DATE = ['type' => 'string', 'format' => 'date'];

    private const array MINUTES = ['type' => 'array', 'items' => ['type' => 'integer'], 'minItems' => 7, 'maxItems' => 7, 'description' => 'Monday to Sunday'];

    private const array STATE = ['type' => 'object', 'required' => ['region', 'region_changes', 'weeks'], 'properties' => [
        'region' => ['type' => 'string', 'enum' => Holidays::REGIONS],
        'region_changes' => ['type' => 'array', 'description' => 'Which holidays counted before each day', 'items' => ['type' => 'object', 'properties' => ['from' => self::DATE, 'before' => ['type' => ['string', 'null']]]]],
        'weeks' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['id' => ['type' => 'string'], 'valid_from' => self::DATE, 'minutes' => self::MINUTES]]],
    ]];

    #[ApiOperation(summary: 'The public holidays and the usual working week of the company, with the days they count from.', scope: 'absences:read', permission: 'core.settings.manage', response: self::STATE, tag: 'absences')]
    public function index(WorkCalendar $calendar): JsonResponse
    {
        return response()->json(UsualTimesController::state($calendar));
    }

    #[ApiOperation(summary: 'Set the public holidays of the company. "region_from" is needed once hours or absences exist, and lies after the last hours handed in and the last locked month.', scope: 'absences:write', permission: 'core.settings.manage', response: self::STATE, request: ['type' => 'object', 'required' => ['region'], 'properties' => ['region' => ['type' => 'string', 'enum' => Holidays::REGIONS], 'region_from' => self::DATE]], tag: 'absences')]
    public function region(Request $request, UsualTimes $usual, WorkCalendar $calendar): JsonResponse
    {
        UsualTimesController::setRegion($request, $this->currentUser($request), $usual);

        return response()->json(UsualTimesController::state($calendar));
    }

    #[ApiOperation(summary: 'Set the usual week from a day on, for everybody without a working time of their own, in minutes from Monday to Sunday.', scope: 'absences:write', permission: 'core.settings.manage', response: self::STATE, request: ['type' => 'object', 'required' => ['valid_from', 'minutes'], 'properties' => ['valid_from' => self::DATE, 'minutes' => self::MINUTES]], tag: 'absences')]
    public function week(Request $request, UsualTimes $usual, WorkCalendar $calendar): JsonResponse
    {
        UsualTimesController::setWeek($request, $this->currentUser($request), $usual);

        return response()->json(UsualTimesController::state($calendar));
    }

    #[ApiOperation(summary: 'Remove a usual week that no hours were handed in for yet.', scope: 'absences:write', permission: 'core.settings.manage', response: self::STATE, tag: 'absences')]
    public function destroy(Request $request, string $week, UsualTimes $usual, WorkCalendar $calendar): JsonResponse
    {
        $usual->dropWeek(UsualWeek::query()->findOrFail($week), $this->currentUser($request));

        return response()->json(UsualTimesController::state($calendar));
    }
}
