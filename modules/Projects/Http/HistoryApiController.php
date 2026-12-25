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
use Modules\Projects\Domain\History;
use Modules\Projects\Domain\Project;

/**
 * The history of a project over the API (BL-056).
 */
class HistoryApiController extends Controller
{
    private const array TEXT = ['type' => 'string'];

    private const array ENTRY = ['type' => 'object', 'required' => ['seq', 'occurred_at', 'actor', 'action', 'object', 'fields'], 'properties' => [
        'seq' => ['type' => 'integer'],
        'occurred_at' => ['type' => 'string', 'format' => 'date-time'],
        'actor' => ['type' => 'object', 'required' => ['type', 'id', 'name'], 'properties' => ['type' => self::TEXT, 'id' => ['type' => ['string', 'null']], 'name' => ['type' => ['string', 'null']]]],
        'action' => ['type' => 'string', 'enum' => ['created', 'updated', 'pasted', 'paste_undone', 'fields_changed']],
        'object' => ['type' => 'object', 'required' => ['type', 'id', 'label'], 'properties' => ['type' => ['type' => 'string', 'enum' => ['project', 'contract', 'work_package']], 'id' => self::TEXT, 'label' => ['type' => ['string', 'null']]]],
        'fields' => ['type' => 'array', 'items' => ['type' => ['string', 'null']]],
    ]];

    #[ApiOperation(
        summary: 'Who changed a project, one of its contracts or one of its work packages, newest first, 50 per page ("page"). The action is created, updated, fields_changed (own fields of the company, named as the field is called), pasted or paste_undone (the paste of work packages from a spreadsheet and its undo, listed on the project); the created entries of packages that an undo removed stay in the list. "fields" names the fields a change touched; the audit log keeps no old or new values. A field the user may not read (the money and the hour budget without projects.budget.view, the planned cost without rates.view_cost and the scope rates:read) is null.',
        scope: 'projects:read',
        permission: 'projects.view,project',
        response: ['type' => 'object', 'required' => ['data', 'page', 'pages'], 'properties' => ['data' => ['type' => 'array', 'items' => self::ENTRY], 'page' => ['type' => 'integer'], 'pages' => ['type' => 'integer']]],
        tag: 'projects',
    )]
    public function show(Request $request, string $project, History $history): JsonResponse
    {
        $page = $history->page(Project::query()->findOrFail($project), $this->currentUser($request));

        return response()->json(['data' => $page->items(), 'page' => $page->currentPage(), 'pages' => $page->lastPage()]);
    }

    #[ApiOperation(
        summary: 'The last ten changes in the projects the token user is a member of, newest first, as on the dashboard (S-1810). Each entry is the one of the history of its project, by the same rules.',
        scope: 'projects:read',
        response: ['type' => 'object', 'required' => ['data'], 'properties' => ['data' => ['type' => 'array', 'items' => ['type' => 'object', 'required' => ['project', 'entry'], 'properties' => [
            'project' => ['type' => 'object', 'required' => ['id', 'number', 'name'], 'properties' => ['id' => self::TEXT, 'number' => self::TEXT, 'name' => self::TEXT]],
            'entry' => self::ENTRY,
        ]]]]],
        tag: 'projects',
    )]
    public function latest(Request $request, History $history): JsonResponse
    {
        return response()->json(['data' => $history->latest($this->currentUser($request))]);
    }
}
