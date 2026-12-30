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
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Modules\Projects\Domain\Figures;
use Modules\Projects\Domain\Progress;
use Modules\Projects\Domain\Project;
use Modules\Projects\Domain\ProjectFields;
use Modules\Projects\Domain\Projects;
use Modules\Projects\Domain\WorkBreakdown;
use Modules\Projects\Domain\WorkPackage;

class ProjectApiController extends Controller
{
    /** The own fields (BL-052) stand in "fields", by the id of the field; a restricted field only for those who hold projects.budget.view. */
    private const array SCHEMA = ['type' => 'object', 'required' => ['id', 'number', 'name', 'status', 'booked_minutes'], 'properties' => ['fields' => ['type' => 'object', 'additionalProperties' => ['type' => 'string']]]];

    #[ApiOperation(
        summary: 'Projects the token user may open, by name, 50 per page ("page"). The own fields of the company (BL-052) stand in "fields" by field id; "field[<id>]=<value>" keeps the projects with exactly this value. A restricted field needs projects.budget.view for its values and its filter.',
        scope: 'projects:read',
        response: ['type' => 'object', 'required' => ['data', 'page', 'pages'], 'properties' => ['data' => ['type' => 'array', 'items' => self::SCHEMA], 'page' => ['type' => 'integer'], 'pages' => ['type' => 'integer']]],
        tag: 'projects',
    )]
    public function index(Request $request, Projects $projects, ProjectView $view, ProjectFields $fields): JsonResponse
    {
        $user = $this->currentUser($request);
        $query = $projects->visibleTo($user);
        $fields->filter($query, $request->query('field'), $user);
        $page = $query->orderBy('name')->orderBy('id')->paginate(50);

        return response()->json(['data' => $view->rows(array_values($page->items()), $user), 'page' => $page->currentPage(), 'pages' => $page->lastPage()]);
    }

    /** A work package with its owner and assignees (S-0942), user ids of project members. */
    private const array PACKAGE = [
        'type' => 'object',
        'required' => ['id', 'wbs_code', 'name', 'owner_id', 'assignee_ids', 'role_ids'],
        'properties' => [
            'id' => ['type' => 'string'],
            'wbs_code' => ['type' => 'string'],
            'name' => ['type' => 'string'],
            'owner_id' => ['type' => ['string', 'null']],
            'assignee_ids' => ['type' => 'array', 'items' => ['type' => 'string']],
            'role_ids' => ['type' => 'array', 'items' => ['type' => 'string']],
        ],
    ];

    private const array INT = ['type' => 'integer'];

    private const array INT_OR_NULL = ['type' => ['integer', 'null']];

    /**
     * Plan against actual of a work package (S-0942): whole minutes, money in minor units of
     * the project currency. Sales values need rates.view_sales; cost and planned cost rates.view_cost;
     * over the API both also the scope rates:read (SEC-26).
     */
    private const array FIGURES = [
        'planned_minutes' => self::INT_OR_NULL, 'approved_minutes' => self::INT, 'billable_minutes' => self::INT,
        'sales_minor' => self::INT, 'without_sales' => self::INT, 'planned_cost_minor' => self::INT_OR_NULL, 'cost_minor' => self::INT, 'without_cost' => self::INT, 'purchased_minor' => self::INT,
        'percent_complete' => self::INT, 'margin_minor' => self::INT_OR_NULL, 'margin_percent' => self::INT_OR_NULL,
        'deviation_minutes' => self::INT_OR_NULL, 'deviation_percent' => self::INT_OR_NULL, 'left_minutes' => self::INT_OR_NULL,
        'cost_total_minor' => self::INT, 'deviation_cost_minor' => self::INT_OR_NULL, 'deviation_cost_percent' => self::INT_OR_NULL,
    ];

    /** The project as a whole (S-1917). */
    private const array WHOLE = ['type' => 'object', 'required' => ['planned_minutes', 'booked_minutes', 'approved_minutes', 'billable_minutes', 'percent_complete', 'deviation_minutes', 'deviation_percent', 'left_minutes'], 'properties' => [
        ...self::FIGURES, 'booked_minutes' => self::INT, 'without_planned_cost' => self::INT,
        'own_expenses_minor' => self::INT, 'own_expenses_counted_minor' => self::INT, 'own_expenses_other' => self::INT, 'own_expenses_missing' => ['type' => 'integer', 'description' => 'Of these the ones that should be in the cost.'],
        'income_minor' => self::INT_OR_NULL, 'income_without_sales' => self::INT, 'unpriced_minutes' => self::INT, 'invoices_left_out' => self::INT, 'without_contract' => ['type' => 'integer', 'enum' => [1], 'description' => 'An agreed price without a contract: the income is not known.'],
        'budget_minor' => self::INT, 'used_minor' => self::INT, 'left_minor' => self::INT, 'expenses_minor' => self::INT, 'expenses_not_counted' => self::INT,
    ]];

    /** Own fields of the company by field id; a restricted one needs projects.budget.view on the project (S-1811, S-1812). */
    private const array OWN = ['fields' => ['type' => 'object', 'additionalProperties' => ['type' => 'string']]];

    /** Totals of a contract (S-0944, S-0945); the hour budget needs projects.budget.view, the budget of money (S-1826) also what sales values need, what was invoiced needs invoices.view and the scope invoices:read as well. */
    private const array CONTRACT = [
        'type' => 'object',
        'required' => ['id', 'number', 'totals'],
        'properties' => [
            'id' => ['type' => 'string'],
            'number' => ['type' => 'string'],
            'budget_warnings' => ['type' => 'array', 'items' => self::INT],
            'rounding_minutes' => self::INT_OR_NULL, 'minimum_minutes' => self::INT_OR_NULL,
            ...self::OWN,
            'totals' => [
                'type' => 'object',
                'required' => ['approved_minutes', 'billable_minutes'],
                'properties' => [
                    'approved_minutes' => self::INT, 'billable_minutes' => self::INT, 'budget_minutes' => self::INT_OR_NULL, 'remaining_minutes' => self::INT_OR_NULL,
                    'budget_minor' => self::INT, 'used_minor' => self::INT, 'left_minor' => self::INT, 'expenses_minor' => self::INT, 'expenses_not_counted' => self::INT,
                    'invoiced_minutes' => self::INT, 'not_invoiced_minutes' => self::INT, 'sales_minor' => self::INT, 'without_sales' => self::INT,
                    'invoiced_sales_minor' => self::INT, 'not_invoiced_sales_minor' => self::INT, 'invoiced_without_sales' => self::INT, 'planned_cost_minor' => self::INT_OR_NULL, 'without_planned_cost' => self::INT,
                    'cost_minor' => self::INT, 'without_cost' => self::INT, 'purchased_minor' => self::INT, 'cost_total_minor' => self::INT,
                    'margin_minor' => self::INT_OR_NULL, 'margin_percent' => self::INT_OR_NULL, 'margin_from_invoices' => ['type' => 'integer', 'enum' => [0, 1]], 'invoiced_net_minor' => self::INT, 'invoices_left_out' => self::INT,
                ],
            ],
        ],
    ];

    /**
     * A work package with sub-packages also carries its figures with those of every package
     * below it added (P-5); its own figures stay beside them. The same permissions and scopes.
     */
    private const array INCLUDING_CHILDREN = ['including_children' => ['type' => 'object', 'properties' => [
        ...self::FIGURES, 'booked_minutes' => self::INT, 'without_planned_cost' => self::INT,
    ]]];

    private const array DETAILS = [...self::SCHEMA, 'properties' => [
        ...self::SCHEMA['properties'],
        'health' => ['type' => 'string', 'enum' => ['green', 'amber', 'red']], 'health_reasons' => HealthRuleController::REASONS,
        'health_unknown' => ['type' => 'array', 'description' => 'Rules that are on and could not be counted, because something is missing.', 'items' => ['type' => 'string']],
        'work_packages' => ['type' => 'array', 'items' => [...self::PACKAGE, 'properties' => [...self::PACKAGE['properties'], ...self::FIGURES, ...self::INCLUDING_CHILDREN, ...self::OWN]]],
        'wbs_seen' => ['type' => 'string', 'description' => 'What the order of the work packages is told by, for "seen" when one is moved.'],
        'contracts' => ['type' => 'array', 'items' => self::CONTRACT],
        'totals' => self::WHOLE,
        // What a contract without a rounding or a minimum of its own takes (S-1836).
        'client_rounding' => ['type' => ['object', 'null'], 'properties' => ['rounding' => self::INT, 'minimum' => self::INT]],
    ]];

    /** The plan of a work package (S-0942); the planned cost only for those who may see cost. */
    private const array PLAN = [
        'type' => 'object',
        'required' => ['id', 'wbs_code', 'name', 'planned_minutes'],
        'properties' => ['id' => ['type' => 'string'], 'wbs_code' => ['type' => 'string'], 'name' => ['type' => 'string'], 'planned_minutes' => self::INT_OR_NULL, 'planned_cost_minor' => self::INT_OR_NULL, 'currency' => ['type' => 'string', 'description' => 'Of the planned cost, with it only.'], 'percent_complete' => self::INT],
    ];

    private const array FIGURES_OF = ['type' => 'object', 'required' => ['currency', 'project', 'work_packages', 'contracts'], 'properties' => ['currency' => ['type' => 'string'], 'project' => self::WHOLE, 'work_packages' => self::DETAILS['properties']['work_packages'], 'contracts' => self::DETAILS['properties']['contracts']]];

    #[ApiOperation(summary: 'One project with its own fields ("fields", by field id; a restricted one needs projects.budget.view on the project), members, contracts and work packages (with owner and assignees), plan against approved time per work package and totals per contract. Time counts at the contract its work package had when the time was booked. A work package with sub-packages also has including_children: its figures with those of every package below it. The money budget needs projects.budget.view, sales values rates.view_sales, cost rates.view_cost, invoiced figures invoices.view; sales values and cost also the scope rates:read, invoiced figures the scope invoices:read. A negative not_invoiced figure is invoiced too much, to be credited.', scope: 'projects:read', response: self::DETAILS, tag: 'projects')]
    public function show(Request $request, string $project, Projects $projects, ProjectView $view): JsonResponse
    {
        $user = $this->currentUser($request);

        return response()->json($view->details($projects->visibleTo($user)->findOrFail($project), $user));
    }

    #[ApiOperation(summary: 'Only the figures of a project: percent complete, plan against approved time, values, cost and margin for each work package and contract, as in GET /projects/{project} and with the same rights and scopes. A margin needs both rates.view_sales and rates.view_cost and is null while time has no value or no cost. For a fixed price, a retainer, maintenance and an hour package it takes what was invoiced so far (margin_from_invoices 1, invoiced_net_minor; needs invoices.view and the scope invoices:read as well); invoices_left_out counts issued invoices of the project that name no contract of it. "project" is the project as a whole: its work packages added up, cost_total_minor is the cost of the time and of what was bought, income_minor the value of time by the hour and what was invoiced of agreed prices, each once; it is left out where a price is agreed and the token user may not see invoices, and null while something is not known (unpriced_minutes are on no contract of a project with an agreed price). A deviation is null until the work is done or above its plan; left_minutes is what is left of the plan before that. own_expenses_minor are approved expenses nobody passes on; own_expenses_counted_minor is the part that counts as cost, from the day in the settings.', scope: 'projects:read', response: self::FIGURES_OF, tag: 'projects', notFound: true)]
    public function figures(Request $request, string $project, Projects $projects, ProjectView $view): JsonResponse
    {
        $user = $this->currentUser($request);
        $details = $view->details($projects->visibleTo($user)->findOrFail($project), $user);

        return response()->json(['project' => $details['totals'], ...Arr::only($details, ['currency', 'work_packages', 'contracts'])]);
    }

    private const array EXPLAINED = ['type' => 'object', 'required' => ['day', 'currency', 'figures', 'missing'], 'properties' => [
        'day' => ['type' => 'string', 'format' => 'date', 'description' => 'The figures are those of this day.'], 'currency' => ['type' => 'string'],
        'figures' => ['type' => 'array', 'items' => ['type' => 'object', 'required' => ['key', 'name', 'formula', 'unit', 'state', 'value', 'parts', 'lacks', 'packages', 'entries'], 'properties' => [
            'key' => ['type' => 'string', 'description' => 'As in GET /figures.'], 'name' => ['type' => 'string'], 'formula' => ['type' => 'string'], 'unit' => ['type' => 'string', 'enum' => ['minutes', 'amount', 'percent', 'number']],
            'state' => ['type' => 'string', 'enum' => ['known', 'not_known']], 'value' => ['type' => ['integer', 'null']],
            'parts' => ['type' => 'array', 'items' => ['type' => 'object', 'required' => ['key', 'name', 'sign', 'value'], 'properties' => ['key' => ['type' => 'string'], 'name' => ['type' => 'string'], 'sign' => ['type' => 'integer', 'enum' => [1, -1]], 'value' => ['type' => ['integer', 'null']]]]],
            'lacks' => ['type' => 'array', 'description' => 'Why it is not known.', 'items' => ['type' => 'object', 'required' => ['what', 'count'], 'properties' => ['what' => ['type' => 'string'], 'count' => ['type' => 'integer', 'description' => 'Of unpriced_minutes the minutes.']]]],
            'packages' => ['type' => 'array', 'description' => 'The sum by work package, where it has one.', 'items' => ['type' => 'object', 'required' => ['id', 'name', 'value'], 'properties' => ['id' => ['type' => 'string'], 'name' => ['type' => 'string'], 'value' => ['type' => 'integer']]]],
            'entries' => ['type' => ['string', 'null'], 'description' => 'The page of the single entries, for who may see it.'],
        ]]],
        'missing' => ['type' => 'array', 'items' => ['type' => 'object', 'required' => ['what', 'count', 'packages', 'people', 'who', 'may', 'url'], 'properties' => [
            'what' => ['type' => 'string'], 'count' => ['type' => 'integer', 'description' => 'Of unpriced_minutes the minutes.'],
            'packages' => ['type' => 'array', 'items' => ['type' => 'object', 'required' => ['id', 'name', 'count'], 'properties' => ['id' => ['type' => 'string'], 'name' => ['type' => 'string'], 'count' => ['type' => 'integer']]]],
            'people' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Names of those without a working time.'],
            'who' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Names of those who can repair it; empty where nobody can, as for an amount in another currency.'],
            'may' => ['type' => 'boolean', 'description' => 'Whether the token user can.'], 'url' => ['type' => ['string', 'null'], 'description' => 'Where, for who can.'],
        ]]],
    ]];

    #[ApiOperation(summary: 'How the figures of a project are made and what is missing in them (S-2045): value, state and formula of each figure as in GET /figures, its parts, its sum by work package, and the list of what is missing with who can repair it. The same rights and scopes as GET /projects/{project}/figures; a figure with a part the token user may not see is not there. Who has no working time is told only to who manages the project or absences, with the scope absences:read.', scope: 'projects:read', response: self::EXPLAINED, tag: 'projects')]
    public function explained(Request $request, string $project, Projects $projects, ProjectView $view): JsonResponse
    {
        $user = $this->currentUser($request);

        return response()->json($view->details($projects->visibleTo($user)->findOrFail($project), $user, true)['explained']);
    }

    private const array SAVED = ['type' => 'object', 'required' => ['id', 'number', 'status'], 'properties' => ['id' => ['type' => 'string'], 'number' => ['type' => 'string'], 'status' => ['type' => 'string']]];

    private const array INPUT = ['type' => 'object', 'properties' => [
        'name' => ['type' => 'string', 'maxLength' => 191],
        'company_id' => ['type' => 'string', 'description' => 'The customer.'],
        'billing_model' => ['type' => 'string', 'enum' => Project::BILLING_MODELS],
        'currency' => ['type' => 'string', 'description' => 'One the company uses. It stays once the project holds time or money.'],
        'start_date' => ['type' => ['string', 'null'], 'format' => 'date'],
        'end_date' => ['type' => ['string', 'null'], 'format' => 'date'],
        'budget_minutes' => ['type' => ['integer', 'null'], 'minimum' => 0, 'maximum' => 60000000],
        'budget_minor' => ['type' => ['integer', 'null'], 'minimum' => 0, 'maximum' => 1000000000000],
        'amber_percent' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100],
        'fields' => ['type' => 'object', 'additionalProperties' => ['type' => ['string', 'null']], 'description' => 'Own fields of the company by field id.'],
    ]];

    #[ApiOperation(summary: 'Make a project (S-1867). The person of the token becomes its lead, as on the page. Own fields that must be filled are asked for. The money budget needs projects.budget.view.', scope: 'projects:write', permission: 'projects.create', response: self::SAVED, request: ['required' => ['name', 'company_id', 'billing_model', 'currency'], ...self::INPUT], status: 201, tag: 'projects')]
    public function store(Request $request, ProjectInput $input, Projects $projects): JsonResponse
    {
        return response()->json(ProjectController::made($request, $input, $projects, $this->currentUser($request))->refresh()->only(['id', 'number', 'status']), 201);
    }

    #[ApiOperation(summary: 'Change a project (S-1867). What is not sent stays as it is. "status" closes it or opens it again. Budgets are taken only with projects.budget.view; customer, currency and billing model change only with projects.contracts.manage.', scope: 'projects:write', permission: 'projects.manage,project', response: self::SAVED, request: ['type' => 'object', 'properties' => [...self::INPUT['properties'], 'status' => ['type' => 'string', 'enum' => Project::STATUSES]]], tag: 'projects')]
    public function update(Request $request, string $project, ProjectInput $input, Projects $projects): JsonResponse
    {
        $user = $this->currentUser($request);
        $model = Project::query()->findOrFail($project);
        // The page always sends these; an end before the start is seen also when only one of them comes.
        $request->mergeIfMissing([...$model->only(['name', 'company_id', 'billing_model', 'currency']), 'start_date' => $model->start_date?->toDateString(), 'end_date' => $model->end_date?->toDateString()]);
        $projects->update($model, $input->validate($request, $user, $model), $user, $input->custom($request, $user, $model), $input->currencyFree(...));

        return response()->json($model->refresh()->only(['id', 'number', 'status']));
    }

    #[ApiOperation(
        summary: 'Set the owner and the assignees of a work package; each must be a member of the project. A field that is not sent stays as it is. Assignees do not limit booking time; "role_ids" (work roles of the rates module) do: a package with roles is for people who hold one of them in the project, and for the assignees named.',
        scope: 'projects:write',
        permission: 'projects.wbs.manage,project',
        response: self::PACKAGE,
        request: ['type' => 'object', 'properties' => ['owner_id' => ['type' => ['string', 'null']], 'assignee_ids' => ['type' => 'array', 'maxItems' => 100, 'items' => ['type' => 'string']], 'role_ids' => ['type' => 'array', 'maxItems' => 100, 'items' => ['type' => 'string']]]],
        tag: 'projects',
    )]
    public function people(Request $request, string $project, string $package, WorkBreakdown $wbs, AuditLog $audit): JsonResponse
    {
        $model = Project::query()->findOrFail($project);
        $row = WorkPackage::query()->where('project_id', $model->id)->findOrFail($package);
        $people = WorkPackageController::people($request, $row) ?? ['owner' => $row->owner_id, 'assignees' => $wbs->assigneeIds($row->id), 'roles' => null];
        DB::transaction(function () use ($request, $row, $people, $wbs, $audit): void {
            $fields = $wbs->people($row, $people['owner'], $people['assignees'], $people['roles']);
            if ($fields !== []) {
                $audit->record('projects.work_package.updated', $row, ['fields' => $fields], $this->currentUser($request));
            }
        });

        return response()->json([...$row->only(['id', 'wbs_code', 'name', 'owner_id']), 'assignee_ids' => $wbs->assigneeIds($row->id), 'role_ids' => $wbs->roleIds($row->id)]);
    }

    #[ApiOperation(
        summary: 'Set the plan of a work package: planned hours as whole minutes and the planned cost in minor units of the project currency. The planned cost needs rates.view_cost and the scope rates:write to be set, rates.view_cost and the scope rates:read to be returned. "percent_complete" is refused for a package with others below it, which takes theirs. A field that is not sent stays as it is.',
        scope: 'projects:write',
        permission: 'projects.wbs.manage,project',
        response: self::PLAN,
        request: ['type' => 'object', 'properties' => ['planned_minutes' => [...self::INT_OR_NULL, 'minimum' => 0, 'maximum' => 60000000], 'planned_cost_minor' => [...self::INT_OR_NULL, 'minimum' => 0, 'maximum' => 1000000000000], 'percent_complete' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 100]]],
        tag: 'projects',
    )]
    public function plan(Request $request, string $project, string $package, Figures $figures, AuditLog $audit): JsonResponse
    {
        $user = $this->currentUser($request);
        $model = Project::query()->findOrFail($project);
        $row = WorkPackage::query()->where('project_id', $model->id)->findOrFail($package);
        WorkPackageController::ensureCost($request, $user, $model);
        WorkPackageController::ensurePercent($request, $row);
        /** @var array<string, mixed> $values */
        $values = $request->validate(['planned_minutes' => ['sometimes', 'nullable', 'integer', 'between:0,60000000'], 'planned_cost_minor' => WorkPackageController::PLANNED_COST, 'percent_complete' => ['sometimes', 'integer', 'between:0,100']]);
        $row->fill($values);
        $fields = array_keys($row->getDirty());
        DB::transaction(function () use ($row, $fields, $audit, $user): void {
            if (in_array('planned_cost_minor', $fields, true)) {
                Project::holdCurrency($row->project_id);
            }
            $row->save();
            if ($fields !== []) {
                $audit->record('projects.work_package.updated', $row, ['fields' => $fields], $user);
            }
        });

        return response()->json([...$row->only(['id', 'wbs_code', 'name', 'planned_minutes']), 'percent_complete' => Progress::of(WorkPackage::query()->where('project_id', $model->id)->get())[$row->id], ...($figures->sees($user, $model->id)['cost'] ? ['planned_cost_minor' => $row->planned_cost_minor, 'currency' => $model->currency] : [])]);
    }

    #[ApiOperation(summary: 'Move a work package, with all below it, under another one ("parent_id"; null for the top level) at a "place" among those there, counted from 0 without itself; the numbers follow. With "seen" ("wbs_seen" of the project) it is refused with 422 when somebody moved, added or removed one since. Answers the order that holds now, so a token also needs projects:read. Right in the project: projects.wbs.manage.', scope: 'projects:write', response: ['type' => 'object', 'required' => ['id', 'wbs_code', 'wbs_seen', 'work_packages'], 'properties' => ['id' => ['type' => 'string'], 'wbs_code' => ['type' => 'string'], 'wbs_seen' => ['type' => 'string'], 'work_packages' => ['type' => 'array', 'items' => ['type' => 'object', 'required' => ['id', 'parent_id', 'wbs_code', 'name'], 'properties' => ['id' => ['type' => 'string'], 'parent_id' => ['type' => ['string', 'null']], 'wbs_code' => ['type' => 'string'], 'name' => ['type' => 'string']]]]]], request: ['type' => 'object', 'required' => ['place'], 'properties' => ['parent_id' => ['type' => ['string', 'null']], 'place' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 9999], 'seen' => ['type' => 'string']]], tag: 'projects')]
    public function move(Request $request, string $project, string $package, WorkBreakdown $wbs): JsonResponse
    {
        $row = WorkPackageController::moved($request, $project, $package, $wbs, $this->currentUser($request));
        $all = WorkPackage::query()->where('project_id', $row->project_id)->orderBy('path')->get();

        return response()->json([
            ...$row->only(['id', 'wbs_code']), 'wbs_seen' => WorkBreakdown::order($all),
            'work_packages' => $all->map(fn (WorkPackage $p): array => $p->only(['id', 'parent_id', 'wbs_code', 'name']))->all(),
        ]);
    }
}
