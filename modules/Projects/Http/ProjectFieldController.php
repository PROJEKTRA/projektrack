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
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Projects\Domain\ProjectField;
use Modules\Projects\Domain\ProjectFields;

/**
 * The own fields of the company on its projects (BL-052). They reach every
 * project, so they need the rights of the settings.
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

    private const array SHOWN = ['type' => 'object', 'required' => ['fields', 'hidden'], 'properties' => [...self::SCHEMA['properties'], 'hidden' => ['type' => 'boolean']]];

    public function edit(Request $request, ProjectFields $fields): Response
    {
        return Inertia::render('Projects::Fields', [...$this->shown($request, $fields), 'types' => ProjectField::TYPES]);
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
        $fields->save(self::data($request), $this->currentUser($request));
        Inertia::flash('toast', ['type' => 'success', 'message' => __('projects:saved')]);

        return to_route('projects.fields.edit');
    }

    #[ApiOperation(summary: 'The own fields of the company on its projects (BL-052), in their order. "hidden" says that there are restricted fields the token user may not see.', scope: 'projects:read', permission: 'core.settings.manage', response: self::SHOWN, tag: 'projects')]
    public function apiShow(Request $request, ProjectFields $fields): JsonResponse
    {
        return response()->json(Arr::only($this->shown($request, $fields), ['fields', 'hidden']));
    }

    #[ApiOperation(summary: 'Replace the own fields on projects, up to 20: the order sent is the order shown. A field is named by its id; one that is not sent is removed with its values, except those the token user may not see: they stay. The type of a field cannot change. A restricted field is for those who hold projects.budget.view.', scope: 'core:admin', permission: 'core.settings.manage', response: self::SHOWN, request: self::SCHEMA, tag: 'projects')]
    public function apiUpdate(Request $request, ProjectFields $fields): JsonResponse
    {
        $fields->save(self::data($request), $this->currentUser($request));

        return response()->json(Arr::only($this->shown($request, $fields), ['fields', 'hidden']));
    }

    /** @return list<Data> */
    private static function data(Request $request): array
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

        return array_values(array_map(function (mixed $field): array {
            /** @var array{id?: string|null, name: string, type: string, options?: list<string>, required?: mixed, restricted?: mixed, in_list?: mixed} $field */
            return [
                'id' => isset($field['id']) ? strtolower($field['id']) : null, 'name' => trim($field['name']), 'type' => $field['type'],
                'options' => $field['type'] === 'select' ? array_values(array_unique(array_map(trim(...), $field['options'] ?? []))) : [],
                'required' => filter_var($field['required'] ?? false, FILTER_VALIDATE_BOOL), 'restricted' => filter_var($field['restricted'] ?? false, FILTER_VALIDATE_BOOL),
                'in_list' => filter_var($field['in_list'] ?? false, FILTER_VALIDATE_BOOL),
            ];
        }, $request->array('fields')));
    }
}
