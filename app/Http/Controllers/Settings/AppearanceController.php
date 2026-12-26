<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** How the program looks for the person themselves. Light and dark belong to the device, the rest to the person (S-1816). */
class AppearanceController extends Controller
{
    public function edit(): Response
    {
        return Inertia::render('settings/Appearance');
    }

    public function update(Request $request): RedirectResponse
    {
        $request->validate(['compact' => ['required', 'boolean']]);
        $this->currentUser($request)->forceFill(['compact' => $request->boolean('compact')])->save();

        return back();
    }
}
