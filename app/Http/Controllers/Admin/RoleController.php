<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Http\Controllers\Admin;

use App\Authorization\RoleAdministration;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** Admin > Roles (S-1785): what each role may do, in plain words, and roles of the company's own. */
class RoleController extends Controller
{
    public function __construct(private readonly RoleAdministration $roles) {}

    public function index(Request $request): Response
    {
        $actor = $this->currentUser($request);

        return Inertia::render('admin/Roles', ['roles' => $this->roles->roles($actor), 'projectRoles' => $this->roles->projectRoles($actor), 'groups' => $this->roles->groups($actor)]);
    }

    public function show(Request $request, string $role): Response
    {
        $actor = $this->currentUser($request);
        $roles = [...$this->roles->roles($actor), ...$this->roles->projectRoles($actor)];
        $shown = array_find($roles, fn (array $r): bool => $r['id'] === strtolower($role));
        abort_if($shown === null, 404);

        return Inertia::render('admin/Role', ['role' => $shown, 'roles' => $roles, 'groups' => $this->roles->groups($actor)]);
    }

    public function store(Request $request): RedirectResponse
    {
        $role = $this->roles->copy($this->currentUser($request), $request->string('from')->toString(), $request->only('name', 'description'));

        return $this->done('core:roles_page.created', $role->id);
    }

    public function update(Request $request, string $role): RedirectResponse
    {
        return $this->done('core:roles_page.saved', $this->roles->change($this->currentUser($request), $role, $request->only('name', 'description', 'two_factor', 'give', 'take'))->id);
    }

    public function updateProjectRole(Request $request, string $role): RedirectResponse
    {
        return $this->done('core:roles_page.saved', $this->roles->changeInProjects($this->currentUser($request), $role, $request->only('give', 'take'))->id);
    }

    public function destroy(Request $request, string $role): RedirectResponse
    {
        $this->roles->delete($this->currentUser($request), $role);
        Inertia::flash('toast', ['type' => 'success', 'message' => __('core:roles_page.deleted')]);

        return to_route('admin.roles.index');
    }

    private function done(string $message, string $role): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => __($message)]);

        return to_route('admin.roles.show', $role);
    }
}
