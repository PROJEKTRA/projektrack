<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Work\Http;

use App\Http\Controllers\Controller;
use App\Support\Lists;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Projects\Contracts\ProjectDirectory;
use Modules\Work\Domain\CustomField;
use Modules\Work\Domain\Fields;
use Modules\Work\Domain\IssueType;
use Modules\Work\Domain\IssueTypes;
use Modules\Work\Domain\Pql\PqlWords;

/**
 * Own fields of the company on its tasks (PRD-TASK-03).
 *
 * @phpstan-import-type Data from Fields
 */
class FieldController extends Controller
{
    public function index(Fields $fields, IssueTypes $types, ProjectDirectory $projects): Response
    {
        return Inertia::render('Work::Fields', [
            'fields' => self::rows($fields), 'kinds' => CustomField::KINDS,
            'types' => array_map(fn (IssueType $t): array => ['id' => $t->id, 'name' => $types->name($t)], $types->all()),
            'projects' => array_map(fn (array $p): array => ['id' => $p['id'], 'name' => $p['name']], $projects->all()),
        ]);
    }

    public function store(Request $request, Fields $fields, PqlWords $words): RedirectResponse
    {
        $fields->save(null, self::data($request, $words), $this->currentUser($request));

        return back();
    }

    public function update(Request $request, string $field, Fields $fields, PqlWords $words): RedirectResponse
    {
        $fields->save($field, self::data($request, $words), $this->currentUser($request));

        return back();
    }

    /** @return list<array{id: string, name: string, kind: string, required: bool, active: bool, options: list<array{id: string, name: string, active: bool}>, project_ids: list<string>|null, type_ids: list<string>|null}> */
    public static function rows(Fields $fields): array
    {
        return array_map(fn (CustomField $f): array => ['id' => $f->id, 'name' => $f->name, 'kind' => $f->kind, 'required' => $f->required, 'active' => $f->active, 'options' => $f->options ?? [], 'project_ids' => $f->project_ids, 'type_ids' => $f->type_ids], $fields->all());
    }

    /** @return Data */
    public static function data(Request $request, PqlWords $words): array
    {
        // An identifier in capitals is the same identifier; stored ones are lower case.
        foreach (['project_ids', 'type_ids'] as $key) {
            if (is_array($request->input($key))) {
                $request->merge([$key => array_map(fn (mixed $id): mixed => is_string($id) ? strtolower($id) : $id, $request->input($key))]);
            }
        }
        $request->validate([
            // Names stand in queries, so they hold no quotes.
            'name' => ['required', 'string', 'max:60', 'not_regex:/["\\\\]/'], 'kind' => ['required', Rule::in(CustomField::KINDS)], 'required' => ['required', 'boolean'], 'active' => ['required', 'boolean'],
            'options' => ['sometimes', 'list', 'max:200'], 'options.*.id' => ['nullable', 'string', 'max:26'], 'options.*.name' => ['required', 'string', 'max:80', 'not_regex:/["\\\\]/'], 'options.*.active' => ['sometimes', 'boolean'],
            'project_ids' => ['nullable', 'list', 'max:1000'], 'project_ids.*' => ['string', 'ulid', Rule::exists('projects', 'id')], 'type_ids' => ['nullable', 'list', 'max:100'], 'type_ids.*' => ['string', 'ulid'],
        ]);
        // A query would take it for the field every task has.
        if ($words->taken($request->string('name')->trim()->toString())) {
            throw ValidationException::withMessages(['name' => __('work:errors.field_name')]);
        }
        $options = [];
        foreach ($request->array('options') as $o) {
            if (is_array($o) && is_string($o['name'] ?? null)) {
                $options[] = ['id' => is_string($o['id'] ?? null) ? $o['id'] : null, 'name' => trim($o['name']), 'active' => filter_var($o['active'] ?? true, FILTER_VALIDATE_BOOL)];
            }
        }
        // Nothing chosen is everywhere.
        $ids = fn (string $key): ?array => Lists::strings($request->array($key)) ?: null;

        return [
            'name' => $request->string('name')->trim()->toString(), 'kind' => $request->string('kind')->toString(), 'required' => $request->boolean('required'), 'active' => $request->boolean('active'),
            'options' => $options, 'project_ids' => $ids('project_ids'), 'type_ids' => $ids('type_ids'),
        ];
    }
}
