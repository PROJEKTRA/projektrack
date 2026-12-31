<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Projects\Http;

use App\Api\ApiOperation;
use App\Http\Controllers\Controller;
use App\I18n\Formats;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Modules\Projects\Domain\Plan;
use Modules\Projects\Domain\PlanSheet;
use Modules\Projects\Domain\Project;

/**
 * The plan of a project over the API: work packages, milestones and
 * dependencies. Tasks have their own API and their own scopes.
 */
class PlanApiController extends Controller
{
    private const array TEXT = ['type' => 'string'];

    private const array DAY = ['type' => ['string', 'null'], 'format' => 'date'];

    private const array LINK = ['type' => 'object', 'required' => ['from', 'to', 'kind'], 'properties' => ['from' => self::TEXT, 'to' => self::TEXT, 'kind' => ['type' => 'string', 'enum' => ['FS', 'SS', 'FF', 'SF']], 'lag' => ['type' => 'integer', 'minimum' => -365, 'maximum' => 365]]];

    private const array MILESTONE = ['type' => 'object', 'required' => ['name', 'due_date'], 'properties' => ['name' => self::TEXT, 'due_date' => ['type' => 'string', 'format' => 'date'], 'status' => ['type' => 'string', 'enum' => ['open', 'reached']], 'billing_relevant' => ['type' => 'boolean'], 'work_package_id' => ['type' => ['string', 'null']]]];

    private const array ID = ['type' => 'object', 'required' => ['id'], 'properties' => ['id' => self::TEXT]];

    #[ApiOperation(
        summary: 'The plan of a project: work packages and milestones with their days ("key" is type:id; "from" and "to" also span what is below), and the dependencies between them in days. "late" marks a dependency that does not hold. Tasks are not part of it.',
        scope: 'projects:read',
        permission: 'projects.view,project',
        response: ['type' => 'object', 'required' => ['items', 'links'], 'properties' => [
            'items' => ['type' => 'array', 'items' => ['type' => 'object', 'required' => ['key', 'type', 'id', 'parent', 'code', 'name', 'start', 'end', 'done'], 'properties' => ['key' => self::TEXT, 'type' => self::TEXT, 'id' => self::TEXT, 'parent' => ['type' => ['string', 'null']], 'code' => self::TEXT, 'name' => self::TEXT, 'start' => self::DAY, 'end' => self::DAY, 'from' => self::DAY, 'to' => self::DAY, 'done' => ['type' => 'boolean']]]],
            'links' => ['type' => 'array', 'items' => [...self::LINK, 'properties' => ['id' => self::TEXT, ...self::LINK['properties'], 'late' => ['type' => 'boolean']]]],
        ]],
        tag: 'projects',
    )]
    public function show(Request $request, string $project, Plan $plan): JsonResponse
    {
        ['items' => $items, 'links' => $links] = $plan->read(Project::query()->findOrFail($project), $this->currentUser($request), false);

        return response()->json(['items' => $items, 'links' => $links]);
    }

    #[ApiOperation(summary: 'The plan as a PDF, as on the page (S-1868). "paper" is a4, a3 or letter, "landscape" 1 or 0. Tasks stand in it only for a token with the scope work:read as well.', scope: 'projects:read', permission: 'projects.view,project', response: ['type' => 'string', 'contentMediaType' => 'application/pdf'], tag: 'projects', invalid: true)]
    public function export(Request $request, string $project, Plan $plan, PlanSheet $sheet, Formats $formats): Response
    {
        $user = $this->currentUser($request);

        return PlanController::file($request, $project, $user, $plan, $sheet, $formats, $user->tokenCan('work:read'));
    }

    #[ApiOperation(summary: 'Set the first and the last day of a work package ("package") or the day of a milestone ("milestone", only "end"). Both are written; what is not sent is emptied.', scope: 'projects:write', permission: 'projects.wbs.manage,project', response: ['type' => 'null'], request: ['type' => 'object', 'properties' => ['start' => self::DAY, 'end' => self::DAY]], status: 204, tag: 'projects')]
    public function plan(Request $request, string $project, string $type, string $item, Plan $plan): JsonResponse
    {
        PlanController::shift($request, $project, $type, $item, $plan, $this->currentUser($request));

        return response()->json(null, 204);
    }

    #[ApiOperation(summary: 'Add a milestone to a project.', scope: 'projects:write', permission: 'projects.wbs.manage,project', response: self::ID, request: self::MILESTONE, status: 201, tag: 'projects')]
    public function storeMilestone(Request $request, string $project, Plan $plan): JsonResponse
    {
        return response()->json(['id' => PlanController::milestone($request, $project, null, $plan, $this->currentUser($request))->id], 201);
    }

    #[ApiOperation(summary: 'Change a milestone, for example to "reached".', scope: 'projects:write', permission: 'projects.wbs.manage,project', response: self::ID, request: self::MILESTONE, tag: 'projects')]
    public function updateMilestone(Request $request, string $project, string $milestone, Plan $plan): JsonResponse
    {
        return response()->json(['id' => PlanController::milestone($request, $project, $milestone, $plan, $this->currentUser($request))->id]);
    }

    #[ApiOperation(summary: 'Delete a milestone with its dependencies.', scope: 'projects:write', permission: 'projects.wbs.manage,project', response: ['type' => 'null'], status: 204, tag: 'projects')]
    public function destroyMilestone(Request $request, string $project, string $milestone, Plan $plan): JsonResponse
    {
        $plan->dropMilestone(Project::query()->findOrFail($project), $milestone, $this->currentUser($request));

        return response()->json(null, 204);
    }

    #[ApiOperation(summary: 'Let the item "to" wait for the item "from", both as type:id. FS finish to start, SS start to start, FF finish to finish, SF start to finish; "lag" in calendar days, negative for a lead. A dependency between the same two items is changed.', scope: 'projects:write', permission: 'projects.wbs.manage,project', response: self::ID, request: self::LINK, status: 201, tag: 'projects')]
    public function link(Request $request, string $project, Plan $plan): JsonResponse
    {
        return response()->json(['id' => PlanController::connect($request, $project, $plan, $this->currentUser($request))->id], 201);
    }

    #[ApiOperation(summary: 'Remove a dependency.', scope: 'projects:write', permission: 'projects.wbs.manage,project', response: ['type' => 'null'], status: 204, tag: 'projects')]
    public function unlink(Request $request, string $project, string $link, Plan $plan): JsonResponse
    {
        $plan->unlink(Project::query()->findOrFail($project), $link, $this->currentUser($request));

        return response()->json(null, 204);
    }
}
