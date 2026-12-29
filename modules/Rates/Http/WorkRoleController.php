<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Rates\Http;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Projects\Contracts\ProjectDirectory;
use Modules\Rates\Domain\WorkRoles;

/** The overview of the work roles (S-1746); the other actions on the page are those of the rates page. */
class WorkRoleController extends Controller
{
    public function index(Request $request, WorkRoles $roles, ProjectDirectory $projects, TenantContext $tenant): Response
    {
        return Inertia::render('Rates::WorkRoles', [
            'roles' => $roles->overview($projects, $this->currentUser($request)),
            'choices' => [
                'user' => User::query()->whereNotIn('user_type', ['portal', 'service'])->orderBy('name')->get()->map(fn (User $u): array => ['value' => $u->id, 'text' => $u->name])->all(),
                'project' => array_map(fn (array $p): array => ['value' => $p['id'], 'text' => $p['name']], $projects->active()),
            ],
            'today' => now($tenant->current()->timezone)->toDateString(),
        ]);
    }

    public function destroy(Request $request, string $role, WorkRoles $roles): RedirectResponse
    {
        $roles->delete($role, $this->currentUser($request));

        return back();
    }
}
