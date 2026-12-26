<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Projects\Http;

use App\Api\ApiOperation;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Projects\Domain\Contract;
use Modules\Projects\Domain\Project;
use Modules\Projects\Domain\ProjectField;
use Modules\Projects\Domain\ProjectFields;
use Modules\Projects\Domain\WorkPackage;

/**
 * The own fields of the company on its projects (BL-052), work packages (S-1811) and contracts (S-1812).
 * They reach every project, so they need the rights of the settings. Which kind is said by "object".
 *
 * @phpstan-import-type Data from ProjectFields
 */
class ProjectFieldController extends Controller
{
    private const array SCHEMA = [
        'type' => 'object',
        'required' => ['fields'],
        'properties' => ['fields' => ['type' => 'array', 'maxItems' => ProjectFields::MAX, 'items' => ['type' => 'object', 'required' => ['name', 'type'], 'properties' => [
            'id' => ['type' => ['string', 'null']], 'name' => ['type' => 'string', 'maxLength' => 60], 'type' => ['type' => 'string', 'enum' => ProjectField::TYPES],
            'options' => ['type' => 'array', 'maxItems' => ProjectFields::MAX_OPTIONS, 'items' => ['type' => 'string', 'maxLength' => 100]],
            'required' => ['type' => 'boolean'], 'restricted' => ['type' => 'boolean'], 'in_list' => ['type' => 'boolean'],
        ]]]],
    ];

    private const array VALUES = ['type' => 'object', 'additionalProperties' => ['type' => ['string', 'null'], 'maxLength' => 255]];

    private const array FILLED = ['type' => 'object', 'required' => ['fields'], 'properties' => ['fields' => self::VALUES]];

    private const array SHOWN = ['type' => 'object', 'required' => ['fields', 'hidden'], 'properties' => [...self::SCHEMA['properties'], 'hidden' => ['type' => 'boolean']]];

    public function edit(Request $request, ProjectFields $fields): Response
    {
        $object = self::object($request);

        return Inertia::render('Projects::Fields', [...$this->shown($request, $fields->of($object)), 'types' => ProjectField::TYPES, 'object' => $object, 'objects' => array_keys(ProjectFields::OBJECTS)]);
    }

    /** @return array{fields: list<array<string, mixed>>, hidden: bool, max: int} the fields the person may see, and only that there are others (S-1797) */
    private function shown(Request $request, ProjectFields $fields): array
    {
        $visible = $fields->visible($this->currentUser($request), null);
        $others = count($fields->all()) - count($visible);

        return ['fields' => ProjectFields::meta($visible), 'hidden' => $others > 0, 'max' => ProjectFields::MAX - $others];
    }

    public function update(Request $request, ProjectFields $fields): RedirectResponse
    {
        $object = self::object($request);
        $fields->of($object)->save(self::data($request, $object), $this->currentUser($request));
        Inertia::flash('toast', ['type' => 'success', 'message' => __('projects:saved')]);

        return to_route('projects.fields.edit', $object === 'project' ? [] : ['object' => $object]);
    }

    #[ApiOperation(summary: 'The own fields of the company on its projects (BL-052), in their order; those of work packages with "?object=work_package", those of contracts with "?object=contract". "hidden" says that there are restricted fields the token user may not see.', scope: 'projects:read', permission: 'core.settings.manage', response: self::SHOWN, tag: 'projects')]
    public function apiShow(Request $request, ProjectFields $fields): JsonResponse
    {
        return response()->json(Arr::only($this->shown($request, $fields->of(self::object($request))), ['fields', 'hidden']));
    }

    #[ApiOperation(summary: 'Replace the own fields on projects, up to 20 (of work packages with "object=work_package", of contracts with "object=contract"): the order sent is the order shown. A field is named by its id; one that is not sent is removed with its values, except those the token user may not see: they stay. The type of a field cannot change. A restricted field is for those who hold projects.budget.view.', scope: 'core:admin', permission: 'core.settings.manage', response: self::SHOWN, request: self::SCHEMA, tag: 'projects')]
    public function apiUpdate(Request $request, ProjectFields $fields): JsonResponse
    {
        $object = self::object($request);
        $fields->of($object)->save(self::data($request, $object), $this->currentUser($request));

        return response()->json(Arr::only($this->shown($request, $fields->of($object)), ['fields', 'hidden']));
    }

    /** @return key-of<ProjectFields::OBJECTS> */
    private static function object(Request $request): string
    {
        $request->validate(['object' => ['sometimes', Rule::in(array_keys(ProjectFields::OBJECTS))]]);
        $object = $request->string('object', 'project')->toString();

        return isset(ProjectFields::OBJECTS[$object]) ? $object : 'project';
    }

    /** @return list<Data> */
    private static function data(Request $request, string $object): array
    {
        $request->validate([
            'fields' => ['present', 'list', 'max:'.ProjectFields::MAX],
            'fields.*' => ['array:id,name,type,options,required,restricted,in_list'],
            'fields.*.id' => ['nullable', 'string', 'ulid', 'distinct'],
            'fields.*.name' => ['required', 'string', 'max:60', 'distinct:ignore_case'],
            'fields.*.type' => ['required', Rule::in(ProjectField::TYPES)],
            'fields.*.options' => ['nullable', 'required_if:fields.*.type,select', 'list', 'max:'.ProjectFields::MAX_OPTIONS],
            'fields.*.options.*' => ['required', 'string', 'max:100'],
            'fields.*.required' => ['sometimes', 'boolean'],
            'fields.*.restricted' => ['sometimes', 'boolean'],
            'fields.*.in_list' => ['sometimes', 'boolean'],
        ]);

        return array_values(array_map(function (mixed $field) use ($object): array {
            /** @var array{id?: string|null, name: string, type: string, options?: list<string>, required?: mixed, restricted?: mixed, in_list?: mixed} $field */
            return [
                'id' => isset($field['id']) ? strtolower($field['id']) : null, 'name' => trim($field['name']), 'type' => $field['type'],
                'options' => $field['type'] === 'select' ? array_values(array_unique(array_map(trim(...), $field['options'] ?? []))) : [],
                'required' => filter_var($field['required'] ?? false, FILTER_VALIDATE_BOOL), 'restricted' => filter_var($field['restricted'] ?? false, FILTER_VALIDATE_BOOL),
                // Only projects have a list with columns.
                'in_list' => $object === 'project' && filter_var($field['in_list'] ?? false, FILTER_VALIDATE_BOOL),
            ];
        }, $request->array('fields')));
    }

    #[ApiOperation(summary: 'Fill in the own fields of a work package (S-1811): a value by field id, null clears it; a field that is not sent stays as it is. A restricted field needs projects.budget.view on the project; for everybody else it does not exist.', scope: 'projects:write', permission: 'projects.wbs.manage,project', response: self::FILLED, request: self::FILLED, tag: 'projects')]
    public function apiPackage(Request $request, string $project, string $package, ProjectFields $fields): JsonResponse
    {
        $model = Project::query()->findOrFail($project);

        return $this->fill($request, $fields->of('work_package'), $model, WorkPackage::query()->where('project_id', $model->id)->findOrFail($package));
    }

    #[ApiOperation(summary: 'Fill in the own fields of a contract (S-1812): a value by field id, null clears it; a field that is not sent stays as it is. A restricted field needs projects.budget.view on the project; for everybody else it does not exist. Invoices already issued stay as they are.', scope: 'projects:write', permission: 'projects.contracts.manage,project', response: self::FILLED, request: self::FILLED, tag: 'projects')]
    public function apiContract(Request $request, string $project, string $contract, ProjectFields $fields): JsonResponse
    {
        $model = Project::query()->findOrFail($project);

        return $this->fill($request, $fields->of('contract'), $model, Contract::query()->where('project_id', $model->id)->findOrFail($contract));
    }

    private function fill(Request $request, ProjectFields $fields, Project $project, WorkPackage|Contract $row): JsonResponse
    {
        $request->validate(['fields' => ['present', 'array']]);
        $user = $this->currentUser($request);
        $values = $fields->read($request->input('fields'), $user, $project, $row->id);
        DB::transaction(fn () => $fields->put($row, $values, $user));

        return response()->json(['fields' => (object) ($fields->values([$row->id], $fields->visible($user, $project))[$row->id] ?? [])]);
    }
}
