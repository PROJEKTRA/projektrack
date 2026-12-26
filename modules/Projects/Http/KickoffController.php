<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Projects\Http;

use App\Api\ApiOperation;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Modules\Projects\Domain\KickoffList;
use Modules\Projects\Domain\Project;

/** The list of a project's start (S-1805), for the page and for apps. */
class KickoffController extends Controller
{
    private const array LIST = ['type' => 'object', 'required' => ['closed', 'points'], 'properties' => ['closed' => ['type' => 'boolean'], 'points' => ['type' => 'array', 'items' => ['type' => 'object', 'required' => ['id', 'text', 'done_at', 'done_by'], 'properties' => ['id' => ['type' => 'string'], 'text' => ['type' => 'string'], 'done_at' => ['type' => ['string', 'null'], 'format' => 'date-time'], 'done_by' => ['type' => ['string', 'null'], 'description' => 'Name of the person.']]]]]];

    public function __construct(private readonly KickoffList $list) {}

    public function begin(Request $request, string $project): RedirectResponse
    {
        $this->start(Project::query()->findOrFail($project));

        return back();
    }

    public function update(Request $request, string $project): RedirectResponse
    {
        $this->save($request, Project::query()->findOrFail($project), $this->currentUser($request));

        return back();
    }

    public function tick(Request $request, string $project, string $point): RedirectResponse
    {
        $this->list->tick(Project::query()->findOrFail($project), $point, $this->flag($request, 'done'), $this->currentUser($request));

        return back();
    }

    public function close(Request $request, string $project): RedirectResponse
    {
        $this->list->close(Project::query()->findOrFail($project), $this->flag($request, 'closed'), $this->currentUser($request));

        return back();
    }

    #[ApiOperation(summary: 'The list of what must be settled at the start of a project. A project from before 0.26 has none ("points" is empty).', scope: 'projects:read', permission: 'projects.view,project', response: self::LIST, tag: 'projects')]
    public function apiShow(string $project): JsonResponse
    {
        return response()->json($this->list->read(Project::query()->findOrFail($project)));
    }

    #[ApiOperation(summary: 'Start the list with the five usual points, for a project that has none. Sent twice it changes nothing.', scope: 'projects:write', permission: 'projects.manage,project', response: self::LIST, tag: 'projects')]
    public function apiBegin(string $project): JsonResponse
    {
        $model = Project::query()->findOrFail($project);
        $this->start($model);

        return response()->json($this->list->read($model));
    }

    #[ApiOperation(summary: 'Set the whole list: points in their order, with "id" for those that stay. A point left out is removed; what was ticked stays ticked. At most 30.', scope: 'projects:write', permission: 'projects.manage,project', response: self::LIST, request: ['type' => 'object', 'required' => ['points'], 'properties' => ['points' => ['type' => 'array', 'maxItems' => 30, 'items' => ['type' => 'object', 'required' => ['text'], 'properties' => ['id' => ['type' => ['string', 'null']], 'text' => ['type' => 'string', 'maxLength' => 191]]]]]], tag: 'projects')]
    public function apiUpdate(Request $request, string $project): JsonResponse
    {
        $model = Project::query()->findOrFail($project);
        $this->save($request, $model, $this->currentUser($request));

        return response()->json($this->list->read($model));
    }

    #[ApiOperation(summary: 'Tick a point of the list or take the tick away.', scope: 'projects:write', permission: 'projects.manage,project', response: self::LIST, request: ['type' => 'object', 'required' => ['done'], 'properties' => ['done' => ['type' => 'boolean']]], tag: 'projects')]
    public function apiTick(Request $request, string $project, string $point): JsonResponse
    {
        $model = Project::query()->findOrFail($project);
        $this->list->tick($model, $point, $this->flag($request, 'done'), $this->currentUser($request));

        return response()->json($this->list->read($model));
    }

    #[ApiOperation(summary: 'Close the list, or open it again.', scope: 'projects:write', permission: 'projects.manage,project', response: self::LIST, request: ['type' => 'object', 'required' => ['closed'], 'properties' => ['closed' => ['type' => 'boolean']]], tag: 'projects')]
    public function apiClose(Request $request, string $project): JsonResponse
    {
        $model = Project::query()->findOrFail($project);
        $this->list->close($model, $this->flag($request, 'closed'), $this->currentUser($request));

        return response()->json($this->list->read($model));
    }

    /** The usual five for a project that has no list; pressed twice it changes nothing. */
    private function start(Project $project): void
    {
        if ($this->list->texts($project) === []) {
            $this->list->begin($project);
        }
    }

    private function save(Request $request, Project $project, User $user): void
    {
        /** @var array{points: list<array{id?: string|null, text: string}>} $data */
        $data = $request->validate([
            'points' => ['present', 'list', 'max:'.KickoffList::MAX],
            'points.*' => ['array:id,text'],
            'points.*.id' => ['nullable', 'ulid', 'distinct:ignore_case'],
            'points.*.text' => ['required', 'string', 'max:191'],
        ]);
        $this->list->save($project, $data['points'], $user);
    }

    private function flag(Request $request, string $name): bool
    {
        $request->validate([$name => ['required', 'boolean']]);

        return $request->boolean($name);
    }
}
