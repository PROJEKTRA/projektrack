<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Http\Controllers;

use App\Api\ApiOperation;
use App\SavedViews\SavedView;
use App\SavedViews\SavedViews;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;

/**
 * Lists kept under a name (S-1808, S-1809). Each list decides itself who may open it.
 */
class SavedViewController extends Controller
{
    private const array VIEW = ['type' => 'object', 'required' => ['id', 'name', 'shared', 'own', 'tile', 'address'], 'properties' => [
        'id' => ['type' => 'string'], 'name' => ['type' => 'string'], 'shared' => ['type' => 'boolean'], 'own' => ['type' => 'boolean'], 'removable' => ['type' => 'boolean'], 'tile' => ['type' => 'boolean'],
        'address' => ['type' => 'object'],
    ]];

    private const array ID = ['type' => 'object', 'required' => ['id'], 'properties' => ['id' => ['type' => 'string']]];

    /** Opened by the list and by the dashboard: the address is looked at again for who opens it. */
    public function open(Request $request, string $view, SavedViews $views): RedirectResponse
    {
        [$url, $changed] = $views->lead($view, $this->currentUser($request));
        if ($changed) {
            Inertia::flash('toast', ['type' => 'info', 'message' => __('core:views.left_out')]);
        }

        return redirect($url);
    }

    public function store(Request $request, SavedViews $views): RedirectResponse
    {
        $view = $this->keep($request, null, $views);

        return to_route('views.open', $view->id);
    }

    public function update(Request $request, string $view, SavedViews $views): RedirectResponse
    {
        $this->keep($request, $view, $views);

        return to_route('views.open', $view);
    }

    public function destroy(Request $request, string $view, SavedViews $views): RedirectResponse
    {
        $views->delete($view, $this->currentUser($request));

        return back();
    }

    public function tile(Request $request, string $view, SavedViews $views): RedirectResponse
    {
        $request->validate(['tile' => ['required', 'boolean']]);
        $views->tile($view, $request->boolean('tile'), $this->currentUser($request));

        return back();
    }

    #[ApiOperation(summary: 'Saved views of a list: the own ones and those others share. "list" is invoices, quotes, portfolio or board:<project id>; the token needs the read scope of the module as well. "address" holds the filters, order and groups as the page of the list takes them, without parts the token user may not see.', scope: 'core:read', response: ['type' => 'object', 'required' => ['views'], 'properties' => ['views' => ['type' => 'array', 'items' => self::VIEW]]])]
    public function apiIndex(Request $request, SavedViews $views): JsonResponse
    {
        $request->validate(['list' => ['required', 'string', 'max:60']]);

        return response()->json(['views' => $views->of($request->string('list')->toString(), $this->currentUser($request), $this->scopes($request))]);
    }

    #[ApiOperation(summary: 'Save a view: "list", "name", "address" and "shared". Parts of the address the list does not know are left out.', scope: 'core:write', response: self::ID, status: 201)]
    public function apiStore(Request $request, SavedViews $views): JsonResponse
    {
        return response()->json(['id' => $this->keep($request, null, $views, $this->scopes($request))->id], 201);
    }

    #[ApiOperation(summary: 'Change an own view: "name", "address" and "shared"; the list stays.', scope: 'core:write', response: self::ID)]
    public function apiUpdate(Request $request, string $view, SavedViews $views): JsonResponse
    {
        return response()->json(['id' => $this->keep($request, $view, $views, $this->scopes($request))->id]);
    }

    #[ApiOperation(summary: 'Remove an own view, or with core.settings.manage a shared one of somebody else.', scope: 'core:write', status: 204)]
    public function apiDestroy(Request $request, string $view, SavedViews $views): JsonResponse
    {
        $views->delete($view, $this->currentUser($request));

        return response()->json(null, 204);
    }

    #[ApiOperation(summary: 'Put a view on the dashboard of the token user ("tile": true) or take it away. Boards have no tile.', scope: 'core:write', status: 204)]
    public function apiTile(Request $request, string $view, SavedViews $views): JsonResponse
    {
        $request->validate(['tile' => ['required', 'boolean']]);
        $views->tile($view, $request->boolean('tile'), $this->currentUser($request), $this->scopes($request));

        return response()->json(null, 204);
    }

    private function keep(Request $request, ?string $id, SavedViews $views, ?Closure $mayRead = null): SavedView
    {
        $request->validate(['list' => [$id === null ? 'required' : 'sometimes', 'string', 'max:60'], 'name' => ['required', 'string', 'max:80'], 'shared' => ['required', 'boolean'], 'address' => ['present', 'array', 'max:50']]);

        return $views->save($id, $request->string('list')->toString(), $request->string('name')->trim()->toString(), $request->array('address'), $request->boolean('shared'), $this->currentUser($request), $mayRead);
    }

    /** @return Closure(string): bool */
    private function scopes(Request $request): Closure
    {
        $user = $this->currentUser($request);

        return fn (string $scope): bool => $user->tokenCan($scope);
    }
}
