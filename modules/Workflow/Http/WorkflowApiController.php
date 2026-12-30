<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Workflow\Http;

use App\Api\ApiOperation;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Workflow\Contracts\Workflow;
use Modules\Workflow\Contracts\WorkflowItems;
use Modules\Workflow\Domain\Definitions;

class WorkflowApiController extends Controller
{
    private const array TEXT = ['type' => 'string'];

    private const array KEYS = ['type' => 'array', 'items' => ['type' => 'string']];

    private const array STATUSES = ['type' => 'array', 'items' => ['type' => 'object', 'required' => ['key', 'name', 'category'], 'properties' => ['key' => self::TEXT, 'name' => self::TEXT, 'category' => ['type' => 'string', 'enum' => Workflow::CATEGORIES], 'x' => ['type' => ['integer', 'null'], 'description' => 'Place in the drawing, when it was given one by hand; null takes it away.'], 'y' => ['type' => ['integer', 'null']]]]];

    private const array TRANSITIONS = ['type' => 'array', 'items' => ['type' => 'object', 'required' => ['key', 'name', 'from', 'to', 'who', 'require', 'assign'], 'properties' => [
        'key' => self::TEXT, 'name' => self::TEXT, 'from' => self::KEYS, 'to' => self::TEXT, 'who' => ['type' => 'string', 'enum' => Workflow::WHO],
        'require' => [...self::KEYS, 'description' => 'What the task needs first: assignee, estimate, due_date, work_package, comment, children_done, description, start_date, sprint, label, time, "field:{id}" for an own field, or "approval" where Advanced automation is on: the step is closed until the people a rule names have approved.'], 'assign' => ['type' => 'string', 'enum' => Workflow::ASSIGN],
        'roles' => [...self::KEYS, 'description' => 'Ids of roles in the project, with "who" = "role". Left out when publishing, it stays as it is, as do "other" and "tell".'],
        'other' => ['type' => 'boolean', 'description' => 'Not for the person who took the step before.'],
        'tell' => [...self::KEYS, 'description' => 'Who is told: assignee, reporter, lead, or "role:{id}".'],
    ]]];

    private const array ID = ['type' => 'object', 'required' => ['id'], 'properties' => ['id' => self::TEXT]];

    private const array WORKFLOW = ['type' => 'object', 'required' => ['id', 'name', 'version', 'statuses', 'transitions'], 'properties' => ['id' => self::TEXT, 'name' => self::TEXT, 'version' => ['type' => 'integer'], 'statuses' => self::STATUSES, 'transitions' => self::TRANSITIONS, 'items' => ['type' => 'object', 'additionalProperties' => ['type' => 'integer']], 'in_use' => ['type' => 'boolean'], 'own' => ['type' => 'boolean']]];

    #[ApiOperation(summary: 'The workflows of the company.', scope: 'workflow:read', permission: 'workflow.view', response: ['type' => 'object', 'required' => ['data'], 'properties' => ['data' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['id' => self::TEXT, 'name' => self::TEXT, 'statuses' => self::KEYS, 'version' => ['type' => 'integer'], 'in_use' => ['type' => 'boolean'], 'own' => ['type' => 'boolean']]]]]], tag: 'workflow')]
    public function index(Definitions $definitions, WorkflowItems $items): JsonResponse
    {
        return response()->json(['data' => WorkflowController::rows($definitions, $items)]);
    }

    #[ApiOperation(summary: 'A workflow as published now, with the number of items per status.', scope: 'workflow:read', permission: 'workflow.view', response: self::WORKFLOW, tag: 'workflow')]
    public function show(string $workflow, Definitions $definitions, WorkflowItems $items): JsonResponse
    {
        return response()->json(WorkflowController::details($workflow, $definitions, $items));
    }

    #[ApiOperation(summary: 'A version as it was published. To bring it back, publish its statuses and transitions with "version" of the current one.', scope: 'workflow:read', permission: 'workflow.view', response: ['type' => 'object', 'required' => ['id', 'version', 'statuses', 'transitions'], 'properties' => ['id' => self::TEXT, 'version' => ['type' => 'integer'], 'statuses' => self::STATUSES, 'transitions' => self::TRANSITIONS]], tag: 'workflow')]
    public function version(string $workflow, string $version, Definitions $definitions): JsonResponse
    {
        return response()->json(WorkflowController::version($workflow, (int) $version, $definitions));
    }

    #[ApiOperation(summary: 'Make a workflow from a shipped template.', scope: 'workflow:write', permission: 'workflow.design', response: self::ID, status: 201, request: ['type' => 'object', 'required' => ['name', 'template'], 'properties' => ['name' => self::TEXT, 'template' => ['type' => 'string', 'enum' => ['simple', 'kanban', 'scrum', 'software', 'content', 'change']]]], tag: 'workflow')]
    public function store(Request $request, Definitions $definitions): JsonResponse
    {
        return response()->json(['id' => WorkflowController::create($request, $definitions, $this->currentUser($request))->id], 201);
    }

    #[ApiOperation(summary: 'Publish a new version. "version" is the one you started from; "replace" names the status that takes the items of each status that is gone.', scope: 'workflow:write', permission: 'workflow.design', response: self::WORKFLOW, request: ['type' => 'object', 'required' => ['name', 'version', 'statuses', 'transitions'], 'properties' => ['name' => self::TEXT, 'version' => ['type' => 'integer'], 'statuses' => self::STATUSES, 'transitions' => self::TRANSITIONS, 'replace' => ['type' => 'object', 'additionalProperties' => self::TEXT]]], tag: 'workflow')]
    public function publish(Request $request, string $workflow, Definitions $definitions, WorkflowItems $items): JsonResponse
    {
        WorkflowController::release($request, $workflow, $definitions, $this->currentUser($request));

        return response()->json(WorkflowController::details($workflow, $definitions, $items));
    }

    #[ApiOperation(summary: 'Delete a workflow nothing uses. Shipped standard ones stay.', scope: 'workflow:write', permission: 'workflow.design', response: ['type' => 'object', 'properties' => ['deleted' => ['type' => 'boolean']]], tag: 'workflow')]
    public function destroy(Request $request, string $workflow, Definitions $definitions): JsonResponse
    {
        $definitions->delete($workflow, $this->currentUser($request));

        return response()->json(['deleted' => true]);
    }
}
