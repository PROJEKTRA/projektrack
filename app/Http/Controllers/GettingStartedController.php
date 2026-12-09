<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Http\Controllers;

use App\Dashboard\Dashboard;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Skip a step of "Getting started" for the whole tenant, or undo that (S-0936).
 */
class GettingStartedController extends Controller
{
    public function skip(Request $request, Dashboard $dashboard): RedirectResponse
    {
        $dashboard->skip($this->step($request), true, $this->currentUser($request));

        return back();
    }

    public function undo(Request $request, Dashboard $dashboard): RedirectResponse
    {
        $dashboard->skip($this->step($request), false, $this->currentUser($request));

        return back();
    }

    private function step(Request $request): string
    {
        $request->validate(['step' => ['required', 'string', 'max:120']]);

        return $request->string('step')->toString();
    }
}
