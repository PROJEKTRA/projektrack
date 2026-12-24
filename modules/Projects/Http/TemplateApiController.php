<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Projects\Http;

use App\Api\ApiOperation;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Projects\Domain\Templates;

/**
 * Project templates over the API.
 */
class TemplateApiController extends Controller
{
    private const array TEXT = ['type' => 'string'];

    private const array ID = ['type' => 'object', 'required' => ['id'], 'properties' => ['id' => self::TEXT]];

    private const array PAYLOAD = ['type' => 'object', 'required' => ['format', 'name'], 'properties' => ['format' => ['type' => 'integer', 'enum' => [1]], 'name' => ['description' => 'A text, or texts by language.'], 'packages' => ['type' => 'array', 'items' => ['type' => 'object']], 'milestones' => ['type' => 'array', 'items' => ['type' => 'object']], 'links' => ['type' => 'array', 'items' => ['type' => 'object']], 'parts' => ['type' => 'object']]];

    #[ApiOperation(summary: 'The gallery of project templates, those of the company first. "days" is the length in working days.', scope: 'projects:read', permission: 'projects.create', response: ['type' => 'object', 'required' => ['data'], 'properties' => ['data' => ['type' => 'array', 'items' => ['type' => 'object', 'required' => ['key', 'own', 'name', 'description', 'category', 'billing_model', 'packages', 'milestones', 'tasks', 'rules', 'days']]]]], tag: 'projects')]
    public function index(Request $request, Templates $templates): JsonResponse
    {
        return response()->json(['data' => $templates->cards($this->currentUser($request))]);
    }

    #[ApiOperation(summary: 'One template as portable JSON, as the import takes it.', scope: 'projects:read', permission: 'projects.create', response: self::PAYLOAD, tag: 'projects')]
    public function show(string $template, Templates $templates): JsonResponse
    {
        return response()->json($templates->payload($template));
    }

    #[ApiOperation(summary: 'Import a template, up to 1 MB.', scope: 'projects:write', permission: 'projects.create', response: self::ID, request: self::PAYLOAD, status: 201, tag: 'projects')]
    public function import(Request $request, Templates $templates): JsonResponse
    {
        return response()->json(['id' => $templates->import($request->getContent(), $this->currentUser($request))->id], 201);
    }

    #[ApiOperation(summary: 'Start a project from a template. Days of the template count from "start_date", without it from today.', scope: 'projects:write', permission: 'projects.create', response: self::ID, request: ['type' => 'object', 'required' => ['name', 'company_id', 'billing_model', 'currency'], 'properties' => ['name' => self::TEXT, 'company_id' => self::TEXT, 'billing_model' => self::TEXT, 'currency' => self::TEXT, 'start_date' => ['type' => ['string', 'null'], 'format' => 'date'], 'end_date' => ['type' => ['string', 'null'], 'format' => 'date'], 'fields' => ['type' => 'object', 'additionalProperties' => ['type' => 'string'], 'description' => 'The own fields of the company by field id; every required one the token user may see is asked, and a required restricted one the user may not see refuses the start.']]], status: 201, tag: 'projects')]
    public function start(Request $request, string $template, ProjectInput $input, Templates $templates): JsonResponse
    {
        $user = $this->currentUser($request);

        return response()->json(['id' => $templates->start($template, $input->validate($request, $user, null), $user, $request->input('fields'))->id], 201);
    }

    #[ApiOperation(summary: 'Make a template of a project: packages, milestones, dependencies, tasks, workflows, board columns and rules, without people, customers, booked time or amounts.', scope: 'projects:write', permission: 'projects.manage,project', response: self::ID, request: ['type' => 'object', 'required' => ['name'], 'properties' => ['name' => self::TEXT, 'description' => self::TEXT]], status: 201, tag: 'projects')]
    public function keep(Request $request, string $project, Templates $templates): JsonResponse
    {
        return response()->json(['id' => TemplateController::keepFrom($request, $project, $templates, $this->currentUser($request))->id], 201);
    }

    #[ApiOperation(summary: 'Delete a template of the company.', scope: 'projects:write', permission: 'projects.create', response: ['type' => 'null'], status: 204, tag: 'projects')]
    public function destroy(Request $request, string $template, Templates $templates): JsonResponse
    {
        $templates->delete($template, $this->currentUser($request));

        return response()->json(null, 204);
    }
}
