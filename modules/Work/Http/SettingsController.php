<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Work\Http;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Work\Domain\Access;
use Modules\Work\Domain\Issues;
use Modules\Work\Domain\IssueType;
use Modules\Work\Domain\IssueTypes;
use Modules\Workflow\Contracts\Workflows;

/**
 * Types of tasks of the company, and what a project does otherwise.
 */
class SettingsController extends Controller
{
    public function types(IssueTypes $types, Workflows $workflows): Response
    {
        return Inertia::render('Work::Types', ['types' => self::rows($types), 'workflows' => $workflows->choices()]);
    }

    public function storeType(Request $request, IssueTypes $types): RedirectResponse
    {
        $types->save(null, self::typeData($request), $this->currentUser($request));

        return back();
    }

    public function updateType(Request $request, string $type, IssueTypes $types): RedirectResponse
    {
        $types->save($type, self::typeData($request), $this->currentUser($request));

        return back();
    }

    public function project(Request $request, string $project, Access $access, Issues $issues, IssueTypes $types, Workflows $workflows): Response
    {
        return Inertia::render('Work::ProjectSettings', ['project' => $access->heading($project, $this->currentUser($request), 'work.boards.manage'), 'settings' => self::projectRows($project, $issues, $types), 'workflows' => $workflows->choices()]);
    }

    public function saveProject(Request $request, string $project, Access $access, Issues $issues, IssueTypes $types): RedirectResponse
    {
        self::saveFor($request, $project, $access, $issues, $types, $this->currentUser($request));
        Inertia::flash('toast', ['type' => 'success', 'message' => __('work:toast.settings')]);

        return back();
    }

    // Shared by the web routes and the API.

    /** @return list<array{id: string, name: string, level: int, workflow_id: string, active: bool}> */
    public static function rows(IssueTypes $types): array
    {
        return array_map(fn (IssueType $t): array => ['id' => $t->id, 'name' => $types->name($t), 'level' => $t->level, 'workflow_id' => $t->workflow_id, 'active' => $t->active], $types->all());
    }

    /** @return array{name: string, level: int, workflow_id: string, active: bool} */
    public static function typeData(Request $request): array
    {
        $request->validate(['name' => ['required', 'string', 'max:60'], 'level' => ['required', 'integer', Rule::in(IssueTypes::LEVELS)], 'workflow_id' => ['required', 'string', 'ulid'], 'active' => ['required', 'boolean']]);

        return ['name' => $request->string('name')->trim()->toString(), 'level' => $request->integer('level'), 'workflow_id' => $request->string('workflow_id')->lower()->toString(), 'active' => $request->boolean('active')];
    }

    /** @return array{key: string, types: list<array{id: string, name: string, enabled: bool, workflow_id: string|null}>} */
    public static function projectRows(string $project, Issues $issues, IssueTypes $types): array
    {
        $own = $types->ownOf($project);

        return ['key' => $issues->project($project)->key, 'types' => array_map(fn (IssueType $t): array => ['id' => $t->id, 'name' => $types->name($t), 'enabled' => $own[$t->id]->enabled ?? true, 'workflow_id' => $own[$t->id]->workflow_id ?? null], array_values(array_filter($types->all(), fn (IssueType $t): bool => $t->active)))];
    }

    public static function saveFor(Request $request, string $project, Access $access, Issues $issues, IssueTypes $types, User $user): void
    {
        $access->project($project, $user, 'work.boards.manage');
        $request->validate(['key' => ['required', 'string', 'regex:/^[A-Z][A-Z0-9]{0,9}\z/'], 'types' => ['sometimes', 'list', 'max:100'], 'types.*.id' => ['required', 'string', 'ulid'], 'types.*.enabled' => ['required', 'boolean'], 'types.*.workflow_id' => ['nullable', 'string', 'ulid']]);
        $issues->rename($project, $request->string('key')->toString(), $user);
        foreach ($request->array('types') as $i => $t) {
            if (is_array($t) && is_string($t['id'] ?? null)) {
                $workflow = $t['workflow_id'] ?? null;
                try {
                    $types->saveFor($project, strtolower($t['id']), filter_var($t['enabled'] ?? true, FILTER_VALIDATE_BOOL), is_string($workflow) && $workflow !== '' ? strtolower($workflow) : null, $user);
                } catch (ValidationException $e) {
                    throw ValidationException::withMessages(["types.{$i}.workflow_id" => $e->validator->errors()->first()]);
                }
            }
        }
    }
}
