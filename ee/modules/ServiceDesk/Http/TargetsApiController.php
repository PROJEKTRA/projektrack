<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\ServiceDesk\Http;

use App\Api\ApiOperation;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Crm\Contracts\CompanyDirectory;
use Modules\Projects\Contracts\ProjectDirectory;
use Modules\ServiceDesk\Domain\Clocks;
use Modules\ServiceDesk\Domain\Hours;
use Modules\ServiceDesk\Domain\ServiceHours;
use Modules\ServiceDesk\Domain\Targets;
use Modules\ServiceDesk\Domain\TargetSet;

class TargetsApiController extends Controller
{
    private const array TEXT = ['type' => 'string'];

    private const array NONE = ['type' => ['string', 'null']];

    private const array SPANS = ['type' => 'array', 'maxItems' => 6, 'description' => 'None for a day off.', 'items' => ['type' => 'object', 'required' => ['from', 'to'], 'properties' => ['from' => ['type' => 'string', 'description' => 'By the clock of the time zone, 08:00.'], 'to' => ['type' => 'string', 'description' => '00:00 is midnight at the end of the day.']]]];

    private const array HOURS = [
        'name' => self::TEXT, 'timezone' => self::TEXT, 'region' => ['type' => 'string', 'description' => 'Region whose public holidays are days off, as in the absence calendar; none without, and always while the module Absences is off.'],
        'company_days' => ['type' => 'boolean', 'description' => 'Days on which the company is closed, from the absence calendar, are days off too.'],
        'week' => ['type' => 'array', 'minItems' => 7, 'maxItems' => 7, 'description' => 'Seven days, Monday first.', 'items' => self::SPANS],
        'days' => ['type' => 'array', 'maxItems' => 200, 'description' => 'Days of their own hours. They win over the week and over holidays.', 'items' => ['type' => 'object', 'required' => ['date', 'name', 'spans'], 'properties' => ['date' => ['type' => 'string', 'format' => 'date'], 'name' => self::TEXT, 'spans' => self::SPANS]]],
    ];

    private const array HOURS_IN = ['type' => 'object', 'required' => ['name', 'timezone', 'region', 'company_days', 'week', 'days'], 'properties' => self::HOURS];

    private const array HOURS_OUT = ['type' => 'object', 'required' => ['id', 'name', 'week'], 'properties' => ['id' => self::TEXT, ...self::HOURS]];

    private const array MINUTES = ['type' => ['integer', 'null'], 'minimum' => 1, 'maximum' => 525600, 'description' => 'Minutes of service; null for no target.'];

    private const array SET = [
        'for' => ['type' => 'string', 'enum' => Targets::SCOPES], 'for_id' => ['type' => ['string', 'null'], 'description' => 'The customer or the contract.'], 'service_hours_id' => self::TEXT,
        'targets' => ['type' => 'object', 'description' => 'By priority.', 'additionalProperties' => ['type' => 'object', 'properties' => ['reply' => self::MINUTES, 'solve' => self::MINUTES]]],
        'warn_percent' => ['type' => 'integer', 'minimum' => 10, 'maximum' => 99, 'description' => 'Share of the time after which the assignee is warned.'],
        'nobody_minutes' => ['type' => ['integer', 'null'], 'minimum' => 1, 'description' => 'Minutes of service after which rules hear that nobody has the request.'],
    ];

    private const array SET_IN = ['type' => 'object', 'required' => ['service_hours_id', 'targets', 'warn_percent'], 'properties' => self::SET];

    private const array SET_OUT = ['type' => 'object', 'required' => ['id', 'for', 'targets'], 'properties' => ['id' => self::TEXT, ...self::SET, 'name' => self::NONE]];

    private const array DONE = ['type' => 'object', 'required' => ['done'], 'properties' => ['done' => ['type' => 'boolean']]];

    #[ApiOperation(summary: 'Hours in which the service works.', scope: 'servicedesk:read', permission: TargetsController::MANAGE, response: ['type' => 'object', 'required' => ['data'], 'properties' => ['data' => ['type' => 'array', 'items' => self::HOURS_OUT]]], tag: 'servicedesk')]
    public function hours(): JsonResponse
    {
        return response()->json(['data' => TargetsController::hours()]);
    }

    #[ApiOperation(summary: 'Add hours of service.', scope: 'servicedesk:write', permission: TargetsController::MANAGE, response: self::HOURS_OUT, status: 201, request: self::HOURS_IN, tag: 'servicedesk')]
    public function storeHours(Request $request, Hours $hours, Clocks $clocks): JsonResponse
    {
        return response()->json(TargetsController::hoursRow(TargetsController::savedHours($request, null, $hours, $clocks, $this->currentUser($request))), 201);
    }

    #[ApiOperation(summary: 'Change hours of service. Running requests are counted by the hours of before until now, and by the new ones from now on.', scope: 'servicedesk:write', permission: TargetsController::MANAGE, response: self::HOURS_OUT, request: self::HOURS_IN, tag: 'servicedesk')]
    public function updateHours(Request $request, string $service, Hours $hours, Clocks $clocks): JsonResponse
    {
        return response()->json(TargetsController::hoursRow(TargetsController::savedHours($request, $service, $hours, $clocks, $this->currentUser($request))));
    }

    #[ApiOperation(summary: 'Remove hours of service. While targets or requests are counted by them, the answer is 422.', scope: 'servicedesk:write', permission: TargetsController::MANAGE, response: self::DONE, tag: 'servicedesk')]
    public function destroyHours(Request $request, string $service, Hours $hours): JsonResponse
    {
        $hours->delete(ServiceHours::query()->findOrFail($service), $this->currentUser($request));

        return response()->json(['done' => true]);
    }

    #[ApiOperation(summary: 'Targets by priority for the first reply and the solution. For a request the set of its contract counts, else that of its customer, else that for all.', scope: 'servicedesk:read', permission: TargetsController::MANAGE, response: ['type' => 'object', 'required' => ['data'], 'properties' => ['data' => ['type' => 'array', 'items' => self::SET_OUT]]], tag: 'servicedesk')]
    public function index(CompanyDirectory $companies, ProjectDirectory $projects): JsonResponse
    {
        return response()->json(['data' => TargetsController::sets($companies, $projects)]);
    }

    #[ApiOperation(summary: 'Set targets for all, a customer ("for": company) or a contract. There is one set for each.', scope: 'servicedesk:write', permission: TargetsController::MANAGE, response: self::SET_OUT, status: 201, request: self::SET_IN, tag: 'servicedesk')]
    public function store(Request $request, Targets $targets, Hours $hours, CompanyDirectory $companies, ProjectDirectory $projects): JsonResponse
    {
        $set = TargetsController::saved($request, null, $targets, $hours, $companies, $projects, $this->currentUser($request));

        return response()->json($this->one($set, $companies, $projects), 201);
    }

    #[ApiOperation(summary: 'Change targets. Open requests keep those they arrived with; whom the set is for stays.', scope: 'servicedesk:write', permission: TargetsController::MANAGE, response: self::SET_OUT, request: self::SET_IN, tag: 'servicedesk')]
    public function update(Request $request, string $set, Targets $targets, Hours $hours, CompanyDirectory $companies, ProjectDirectory $projects): JsonResponse
    {
        return response()->json($this->one(TargetsController::saved($request, $set, $targets, $hours, $companies, $projects, $this->currentUser($request)), $companies, $projects));
    }

    #[ApiOperation(summary: 'Remove targets. Open requests keep those they arrived with.', scope: 'servicedesk:write', permission: TargetsController::MANAGE, response: self::DONE, tag: 'servicedesk')]
    public function destroy(Request $request, string $set, Targets $targets): JsonResponse
    {
        $targets->delete(TargetSet::query()->findOrFail($set), $this->currentUser($request));

        return response()->json(['done' => true]);
    }

    /** @return array<string, mixed> */
    private function one(TargetSet $set, CompanyDirectory $companies, ProjectDirectory $projects): array
    {
        return array_find(TargetsController::sets($companies, $projects), fn (array $s): bool => $s['id'] === $set->id) ?? [];
    }
}
