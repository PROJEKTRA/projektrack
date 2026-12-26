<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Users\Departments;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** Admin > Users > Departments (S-1855). */
class DepartmentController extends Controller
{
    public function __construct(private readonly Departments $departments) {}

    public function index(): Response
    {
        return Inertia::render('admin/Departments', [
            'departments' => $this->departments->all(),
            'people' => Departments::people()->orderBy('name')->orderBy('id')->get()
                ->map(fn (User $u): array => ['id' => $u->id, 'name' => $u->name, 'active' => $u->deactivated_at === null, 'department_id' => $u->department_id])->all(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->departments->save($this->currentUser($request), null, $request->all());

        return $this->done('core:departments.saved');
    }

    public function update(Request $request, string $department): RedirectResponse
    {
        $this->departments->save($this->currentUser($request), $department, $request->all());

        return $this->done('core:departments.saved');
    }

    public function destroy(Request $request, string $department): RedirectResponse
    {
        $this->departments->delete($this->currentUser($request), $department);

        return $this->done('core:departments.deleted');
    }

    private function done(string $message): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => __($message)]);

        return to_route('admin.departments.index');
    }
}
