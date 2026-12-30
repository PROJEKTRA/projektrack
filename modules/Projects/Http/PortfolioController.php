<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Projects\Http;

use App\Api\ApiOperation;
use App\Http\Controllers\Controller;
use App\SavedViews\SavedViews;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Projects\Domain\Project;
use Modules\Projects\Domain\ProjectFields;

/**
 * The portfolio table of projects (BL-053).
 */
class PortfolioController extends Controller
{
    private const array INT_OR_NULL = ['type' => ['integer', 'null']];

    private const array SUM = [
        'type' => 'object',
        'required' => ['projects', 'planned_minutes', 'booked_minutes'],
        'properties' => ['projects' => ['type' => 'integer'], 'planned_minutes' => ['type' => 'integer'], 'booked_minutes' => ['type' => 'integer'], 'budget_used' => ['type' => 'integer']],
    ];

    private const array ROW = [
        'type' => 'object',
        'required' => ['id', 'number', 'name', 'status', 'company', 'lead', 'planned_minutes', 'booked_minutes', 'milestone', 'fields'],
        'properties' => [
            'id' => ['type' => 'string'], 'number' => ['type' => 'string'], 'name' => ['type' => 'string'], 'status' => ['type' => 'string', 'enum' => Project::STATUSES], 'company' => ['type' => 'string'],
            'lead' => ['type' => ['object', 'null'], 'properties' => ['id' => ['type' => 'string'], 'name' => ['type' => 'string']]],
            'health' => ['type' => 'string', 'enum' => ['green', 'amber', 'red']], 'health_reasons' => HealthRuleController::REASONS, 'health_unknown' => HealthRuleController::UNKNOWN,
            'planned_minutes' => self::INT_OR_NULL, 'booked_minutes' => ['type' => 'integer'],
            'budget_used' => self::INT_OR_NULL,
            'milestone' => ['type' => ['object', 'null'], 'properties' => ['name' => ['type' => 'string'], 'due_date' => ['type' => 'string', 'format' => 'date']]],
            'fields' => ['type' => 'object', 'additionalProperties' => ['type' => 'string']],
        ],
    ];

    private const array SCHEMA = [
        'type' => 'object',
        'required' => ['status', 'group', 'sort', 'dir', 'limit', 'truncated', 'columns', 'groups'],
        'properties' => [
            'status' => ['type' => ['string', 'null'], 'enum' => [...Project::STATUSES, null]],
            'group' => ['type' => ['string', 'null'], 'enum' => [...PortfolioView::GROUPS, null]],
            'sort' => ['type' => 'string'], 'dir' => ['type' => 'string', 'enum' => ['asc', 'desc']],
            'filters' => ['type' => 'object', 'additionalProperties' => ['type' => 'string']],
            'limit' => ['type' => 'integer'], 'truncated' => ['type' => 'boolean'],
            'columns' => ['type' => 'array', 'items' => ['type' => 'object', 'required' => ['id', 'name', 'type'], 'properties' => ['id' => ['type' => 'string'], 'name' => ['type' => 'string'], 'type' => ['type' => 'string']]]],
            'groups' => ['type' => 'array', 'items' => ['type' => 'object', 'required' => ['key', 'label', 'rows', 'sum'], 'properties' => [
                'key' => ['type' => ['string', 'null']], 'label' => ['type' => 'string'], 'rows' => ['type' => 'array', 'items' => self::ROW], 'sum' => self::SUM,
            ]]],
        ],
    ];

    public function index(Request $request, PortfolioView $portfolio, ProjectFields $fields, PortfolioViews $views): Response
    {
        $user = $this->currentUser($request);

        return Inertia::render('Projects::Portfolio', [
            ...$portfolio->of($user, $request),
            'statuses' => Project::STATUSES,
            // Who is in no project sees an empty portfolio, with nothing to save.
            'saved' => $views->may($user, '') ? app(SavedViews::class)->bar('portfolio', $user, $request) : null,
            'fields' => ProjectFields::meta($fields->visible($user, null)),
            'canEdit' => $user->can('projects.create'),
        ]);
    }

    #[ApiOperation(
        summary: 'The portfolio: the projects the token user may open in one table, in "groups" (one group without "group"). Query: "status" (all when absent), "group" (customer, lead or status), "sort" (number, name, company, lead, status, health, budget_used, planned, booked, milestone or field.<id> of an own field in the list) with "dir" (asc or desc), and "field[<id>]=<value>" as for the project list. A row has the hours planned (the total planned in its work packages, as on the project page; null without a plan) and booked, the health as on the project page (only for those who hold projects.budget.view on the project, as budget_used), the lead (the first of several), the next open milestone and the own fields marked "in list" in "fields" by field id. "budget_used", the whole percent of the hour budget of the project that is booked (the hour budget itself is not given out), needs projects.budget.view on the project and is missing without it; the "sum" of a group has it only if every project with a budget in the group is seen. At most "limit" projects, "truncated" says more exist: narrow with filters.',
        scope: 'projects:read',
        response: self::SCHEMA,
        tag: 'projects',
    )]
    public function api(Request $request, PortfolioView $portfolio): JsonResponse
    {
        return response()->json($portfolio->of($this->currentUser($request), $request));
    }
}
