<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Projects\Http;

use App\Api\ApiOperation;
use App\Audit\AuditLog;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Modules\Projects\Domain\Project;
use Modules\Projects\Domain\Projects;
use Modules\Projects\Domain\WorkBreakdown;
use Modules\Projects\Domain\WorkPackage;

class ProjectApiController extends Controller
{
    private const array SCHEMA = ['type' => 'object', 'required' => ['id', 'number', 'name', 'status', 'health', 'booked_minutes']];

    #[ApiOperation(
        summary: 'Projects the token user may open, by name, 50 per page ("page").',
        scope: 'projects:read',
        response: ['type' => 'object', 'required' => ['data', 'page', 'pages'], 'properties' => ['data' => ['type' => 'array', 'items' => self::SCHEMA], 'page' => ['type' => 'integer'], 'pages' => ['type' => 'integer']]],
        tag: 'projects',
    )]
    public function index(Request $request, Projects $projects, ProjectView $view): JsonResponse
    {
        $page = $projects->visibleTo($this->currentUser($request))->orderBy('name')->orderBy('id')->paginate(50);

        return response()->json(['data' => $view->rows(array_values($page->items())), 'page' => $page->currentPage(), 'pages' => $page->lastPage()]);
    }

    /** A work package with its owner and assignees (S-0942), user ids of project members. */
    private const array PACKAGE = [
        'type' => 'object',
        'required' => ['id', 'wbs_code', 'name', 'owner_id', 'assignee_ids'],
        'properties' => [
            'id' => ['type' => 'string'],
            'wbs_code' => ['type' => 'string'],
            'name' => ['type' => 'string'],
            'owner_id' => ['type' => ['string', 'null']],
            'assignee_ids' => ['type' => 'array', 'items' => ['type' => 'string']],
        ],
    ];

    private const array DETAILS = [...self::SCHEMA, 'properties' => ['work_packages' => ['type' => 'array', 'items' => self::PACKAGE]]];

    #[ApiOperation(summary: 'One project with members, contracts and work packages (with owner and assignees). The money budget needs projects.budget.view.', scope: 'projects:read', response: self::DETAILS, tag: 'projects')]
    public function show(Request $request, string $project, Projects $projects, ProjectView $view): JsonResponse
    {
        $user = $this->currentUser($request);

        return response()->json($view->details($projects->visibleTo($user)->findOrFail($project), $user));
    }

    #[ApiOperation(
        summary: 'Set the owner and the assignees of a work package; each must be a member of the project. A field that is not sent stays as it is. Assignees do not limit booking time.',
        scope: 'projects:write',
        permission: 'projects.wbs.manage,project',
        response: self::PACKAGE,
        request: ['type' => 'object', 'properties' => ['owner_id' => ['type' => ['string', 'null']], 'assignee_ids' => ['type' => 'array', 'maxItems' => 100, 'items' => ['type' => 'string']]]],
        tag: 'projects',
    )]
    public function people(Request $request, string $project, string $package, WorkBreakdown $wbs, AuditLog $audit): JsonResponse
    {
        $model = Project::query()->findOrFail($project);
        $row = WorkPackage::query()->where('project_id', $model->id)->findOrFail($package);
        $people = WorkPackageController::people($request, $row) ?? ['owner' => $row->owner_id, 'assignees' => $wbs->assigneeIds($row->id)];
        DB::transaction(function () use ($request, $row, $people, $wbs, $audit): void {
            $fields = $wbs->people($row, $people['owner'], $people['assignees']);
            if ($fields !== []) {
                $audit->record('projects.work_package.updated', $row, ['fields' => $fields], $this->currentUser($request));
            }
        });

        return response()->json([...$row->only(['id', 'wbs_code', 'name', 'owner_id']), 'assignee_ids' => $wbs->assigneeIds($row->id)]);
    }
}
