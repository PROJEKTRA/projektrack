<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Http\Controllers\Admin;

use App\Authorization\PortalGate;
use App\Authorization\Preview;
use App\Authorization\UserType;
use App\Http\Controllers\Controller;
use App\Models\Role;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** Look at the program as a role or a person sees it (S-1786). */
class PreviewController extends Controller
{
    public function __construct(private readonly Preview $preview) {}

    public function role(Request $request, string $role): RedirectResponse
    {
        $this->preview->start($request->session(), $this->currentUser($request), Role::query()->findOrFail($role));

        return to_route('dashboard');
    }

    public function person(Request $request, string $user): RedirectResponse
    {
        $person = Preview::person($user) ?? abort(404);
        $this->preview->start($request->session(), $this->currentUser($request), $person);

        return $person->user_type === UserType::Portal ? redirect(PortalGate::start()) : to_route('dashboard');
    }

    public function destroy(Request $request): RedirectResponse
    {
        $subject = $this->preview->end($request->session(), $this->currentUser($request));

        return $subject instanceof Role ? to_route('admin.roles.show', $subject->id) : to_route('dashboard');
    }
}
