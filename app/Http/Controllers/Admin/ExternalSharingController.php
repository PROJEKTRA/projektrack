<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\SharedLinks\ExternalSharing;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Admin > External sharing (BL-061): the domains the tenant allows for shared
 * links and mails to outsiders (the setting itself is in Admin > Settings)
 * and the open links that went to an address outside them, with revocation.
 */
class ExternalSharingController extends Controller
{
    public function index(ExternalSharing $sharing): Response
    {
        return Inertia::render('admin/ExternalSharing', $sharing->report());
    }

    public function revoke(Request $request, ExternalSharing $sharing, string $link): RedirectResponse
    {
        abort_if($sharing->revoke($this->currentUser($request), $link) === 0, 404);
        Inertia::flash('toast', ['type' => 'success', 'message' => __('core:external_sharing.revoked')]);

        return back();
    }

    public function revokeAll(Request $request, ExternalSharing $sharing): RedirectResponse
    {
        $count = $sharing->revoke($this->currentUser($request));
        Inertia::flash('toast', ['type' => 'success', 'message' => __('core:external_sharing.revoked_all', ['count' => $count])]);

        return back();
    }
}
