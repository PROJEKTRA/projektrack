<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Projects\Http;

use App\Api\ApiOperation;
use App\Audit\AuditLog;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Lists;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Modules\Projects\Domain\Categories;
use Modules\Projects\Domain\Contract;
use Modules\Projects\Domain\Figures;
use Modules\Projects\Domain\Project;
use Modules\Projects\Domain\ProjectFields;
use Modules\Projects\Domain\WorkBreakdown;
use Modules\Projects\Domain\WorkPackage;

class WorkPackageController extends Controller
{
    /** Planned cost in minor units of the project currency (S-0942); a field not sent stays as it is. */
    public const array PLANNED_COST = ['sometimes', 'nullable', 'integer', 'between:0,1000000000000'];

    private const array ANSWER = ['type' => 'object', 'required' => ['id', 'wbs_code', 'name'], 'properties' => ['id' => ['type' => 'string'], 'wbs_code' => ['type' => 'string'], 'name' => ['type' => 'string']]];

    private const array INPUT = ['type' => 'object', 'properties' => [
        'name' => ['type' => 'string', 'maxLength' => 191],
        'billable' => ['type' => 'boolean'],
        'parent_id' => ['type' => ['string', 'null'], 'description' => 'Only for a new one.'],
        'status' => ['type' => 'string', 'enum' => WorkPackage::STATUSES, 'description' => 'Only for a change: a new one is always open.'],
        'contract_id' => ['type' => ['string', 'null']],
        'planned_minutes' => ['type' => ['integer', 'null'], 'minimum' => 0, 'maximum' => 60000000],
        'planned_cost_minor' => ['type' => ['integer', 'null'], 'minimum' => 0, 'maximum' => 1000000000000],
        'start_date' => ['type' => ['string', 'null'], 'format' => 'date'],
        'end_date' => ['type' => ['string', 'null'], 'format' => 'date'],
        'percent_complete' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 100],
        'service_category' => ['type' => ['string', 'null'], 'description' => 'Key of a service category, see GET /projects/categories.'],
        'owner_id' => ['type' => ['string', 'null']],
        'assignee_ids' => ['type' => 'array', 'maxItems' => 100, 'items' => ['type' => 'string']],
        'role_ids' => ['type' => 'array', 'maxItems' => 100, 'items' => ['type' => 'string']],
        'fields' => ['type' => 'object', 'additionalProperties' => ['type' => ['string', 'null']], 'description' => 'Own fields of the company by field id.'],
    ]];

    public function store(Request $request, string $project, WorkBreakdown $wbs, AuditLog $audit, ProjectFields $fields): RedirectResponse
    {
        $this->add($request, $project, $wbs, $audit, $fields);

        return to_route('projects.show', $project);
    }

    #[ApiOperation(summary: 'Add a work package, on the top level or below another one ("parent_id"); it comes last there. Planned hours are whole minutes, the planned cost minor units of the project currency; it needs rates.view_cost and the scope rates:write.', scope: 'projects:write', permission: 'projects.wbs.manage,project', response: self::ANSWER, request: ['required' => ['name', 'billable'], ...self::INPUT], status: 201, tag: 'projects')]
    public function apiStore(Request $request, string $project, WorkBreakdown $wbs, AuditLog $audit, ProjectFields $fields): JsonResponse
    {
        return response()->json($this->add($request, $project, $wbs, $audit, $fields)->only(['id', 'wbs_code', 'name']), 201);
    }

    private function add(Request $request, string $project, WorkBreakdown $wbs, AuditLog $audit, ProjectFields $fields): WorkPackage
    {
        $model = Project::query()->findOrFail($project);
        $values = $this->values($request, $model);
        $parent = self::parent($request, $model);
        $people = self::people($request);
        $own = $fields->of('work_package')->read($request->input('fields'), $this->currentUser($request), $model);

        return DB::transaction(function () use ($request, $model, $values, $parent, $people, $wbs, $audit, $fields, $own): WorkPackage {
            $package = $wbs->add($model, $values, $parent);
            $changed = $people === null ? [] : $wbs->people($package, $people['owner'], $people['assignees'], $people['roles']);
            $audit->record('projects.work_package.created', $package, ['code' => $package->wbs_code, ...($changed === [] ? [] : ['fields' => $changed])], $this->currentUser($request));
            $fields->of('work_package')->put($package, $own, $this->currentUser($request));

            return $package;
        });
    }

    public function update(Request $request, string $project, string $package, WorkBreakdown $wbs, AuditLog $audit, ProjectFields $fields): RedirectResponse
    {
        $this->change($request, $project, $package, $wbs, $audit, $fields);

        return to_route('projects.show', $project);
    }

    #[ApiOperation(summary: 'Change a work package. What is not sent stays as it is; "parent_id" is not read here, see move. "percent_complete" is refused for a package with others below it, which takes theirs. The planned cost needs rates.view_cost and the scope rates:write.', scope: 'projects:write', permission: 'projects.wbs.manage,project', response: self::ANSWER, request: self::INPUT, tag: 'projects')]
    public function apiUpdate(Request $request, string $project, string $package, WorkBreakdown $wbs, AuditLog $audit, ProjectFields $fields): JsonResponse
    {
        return response()->json($this->change($request, $project, $package, $wbs, $audit, $fields)->only(['id', 'wbs_code', 'name']));
    }

    private function change(Request $request, string $project, string $package, WorkBreakdown $wbs, AuditLog $audit, ProjectFields $fields): WorkPackage
    {
        $model = Project::query()->findOrFail($project);
        $row = WorkPackage::query()->where('project_id', $model->id)->findOrFail($package);
        // An update changes what is sent; name and billing may be left as they are.
        self::ensurePercent($request, $row);
        // An end before the start is seen also when only one of them comes.
        $request->mergeIfMissing(['start_date' => $row->start_date?->toDateString(), 'end_date' => $row->end_date?->toDateString()]);
        $row->fill($this->values($request, $model, ['sometimes', 'required'], $row->service_category));
        $people = self::people($request, $row);
        $own = $fields->of('work_package')->read($request->input('fields'), $this->currentUser($request), $model, $row->id);
        DB::transaction(function () use ($request, $row, $people, $wbs, $audit, $fields, $own): void {
            $changed = array_keys($row->getDirty());
            if (in_array('planned_cost_minor', $changed, true)) {
                Project::holdCurrency($row->project_id);
            }
            $row->save();
            // Owner and assignees stay as they are when the form does not send them.
            $changed = [...$changed, ...($people === null ? [] : $wbs->people($row, $people['owner'], $people['assignees'], $people['roles']))];
            $audit->record('projects.work_package.updated', $row, ['fields' => $changed], $this->currentUser($request));
            $fields->of('work_package')->put($row, $own, $this->currentUser($request));
        });

        return $row;
    }

    /**
     * Owner and assignees from the input (S-0942), or null when neither is
     * sent. What is not sent stays as it is on the package.
     *
     * @return array{owner: string|null, assignees: list<string>, roles: list<string>|null}|null roles are null when not sent (S-1710)
     */
    public static function people(Request $request, ?WorkPackage $current = null): ?array
    {
        if (! $request->exists('owner_id') && ! $request->exists('assignee_ids') && ! $request->exists('role_ids')) {
            return null;
        }
        $request->validate([
            'owner_id' => ['nullable', 'ulid'],
            'assignee_ids' => ['nullable', 'array', 'max:100'],
            'assignee_ids.*' => ['ulid', 'distinct'],
            'role_ids' => ['nullable', 'array', 'max:100'],
            'role_ids.*' => ['ulid', 'distinct'],
        ]);
        // An identifier in capitals is the same identifier; stored ones are lower case.
        $owner = $request->exists('owner_id') ? $request->input('owner_id') : $current?->owner_id;
        $assignees = $request->exists('assignee_ids') ? array_map(strtolower(...), Lists::strings((array) $request->input('assignee_ids'))) : ($current === null ? [] : app(WorkBreakdown::class)->assigneeIds($current->id));

        $roles = $request->exists('role_ids') ? array_map(strtolower(...), Lists::strings((array) $request->input('role_ids'))) : null;

        return ['owner' => is_string($owner) ? strtolower($owner) : null, 'assignees' => $assignees, 'roles' => $roles];
    }

    public function move(Request $request, string $project, string $package, WorkBreakdown $wbs): RedirectResponse
    {
        self::moved($request, $project, $package, $wbs, $this->currentUser($request));

        return to_route('projects.show', $project);
    }

    /** Shared by the web route and the API. */
    public static function moved(Request $request, string $project, string $package, WorkBreakdown $wbs, User $user): WorkPackage
    {
        $model = Project::query()->findOrFail($project);
        $row = WorkPackage::query()->where('project_id', $model->id)->findOrFail($package);
        $request->validate(['place' => ['required', 'integer', 'between:0,9999'], 'seen' => ['nullable', 'string', 'regex:/^[0-9a-f]{64}\z/']]);
        $wbs->move($model, $row, self::parent($request, $model), $request->integer('place'), $request->filled('seen') ? $request->string('seen')->toString() : null, $user);

        return $row->refresh();
    }

    private static function parent(Request $request, Project $project): ?string
    {
        $request->validate(['parent_id' => ['nullable', 'ulid']]);
        $id = $request->input('parent_id');

        return is_string($id) ? WorkPackage::query()->where('project_id', $project->id)->findOrFail($id)->id : null;
    }

    /**
     * @param  list<string>  $given  the rule for what a new package must have
     * @param  string|null  $category  the one it has: kept also when it is hidden
     * @return array<string, mixed>
     */
    private function values(Request $request, Project $project, array $given = ['required'], ?string $category = null): array
    {
        self::ensureCost($request, $this->currentUser($request), $project);
        if (is_string($request->input('contract_id'))) {
            $request->merge(['contract_id' => strtolower($request->input('contract_id'))]);
        }
        /** @var array<string, mixed> $values */
        $values = Validator::make($request->all(), [
            'name' => [...$given, 'string', 'max:191'],
            'status' => ['sometimes', Rule::in(WorkPackage::STATUSES)],
            'contract_id' => ['nullable', 'ulid', function (string $attribute, mixed $value, callable $fail) use ($project): void {
                if (! Contract::query()->where('project_id', $project->id)->whereKey($value)->exists()) {
                    $fail(__('projects:errors.contract'));
                }
            }],
            'planned_minutes' => ['nullable', 'integer', 'between:0,60000000'],
            'planned_cost_minor' => self::PLANNED_COST,
            'start_date' => ['nullable', 'date_format:Y-m-d', 'after:1900-01-01', 'before:2100-01-01'],
            'end_date' => ['nullable', 'date_format:Y-m-d', 'after:1900-01-01', 'before:2100-01-01', 'after_or_equal:start_date'],
            'percent_complete' => ['sometimes', 'integer', 'between:0,100'],
            'billable' => [...$given, 'boolean'],
            'service_category' => ['nullable', Rule::in(array_keys(array_filter(app(Categories::class)->all(), fn (array $c): bool => ! $c['hidden'] || $c['key'] === $category)))],
        ])->validate();

        return $values;
    }

    /** A package with others below it takes its percent from them (S-1828). */
    public static function ensurePercent(Request $request, WorkPackage $package): void
    {
        if ($request->exists('percent_complete') && WorkPackage::query()->where('parent_id', $package->id)->exists()) {
            throw ValidationException::withMessages(['percent_complete' => __('projects:errors.percent_below')]);
        }
    }

    /** The planned cost is a cost figure: only those who may see cost send it (S-0942), a token with rates:write (SEC-26). */
    public static function ensureCost(Request $request, User $user, Project $project): void
    {
        abort_if($request->exists('planned_cost_minor') && ! app(Figures::class)->setsCost($user, $project->id), 403);
    }
}
