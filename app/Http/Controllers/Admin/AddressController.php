<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Tenancy\Addresses;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** Admin > Address (S-1777): the addresses the workspace is opened at. */
class AddressController extends Controller
{
    public function index(Request $request, Addresses $addresses): Response
    {
        return Inertia::render('admin/Addresses', $addresses->all($request->getHost()));
    }

    public function store(Request $request, Addresses $addresses): RedirectResponse
    {
        $addresses->enter($request->string('host')->toString(), $this->currentUser($request));

        return back();
    }

    public function check(Request $request, Addresses $addresses, string $address): RedirectResponse
    {
        $domain = $addresses->check($address, $this->currentUser($request));
        Inertia::flash('toast', ['type' => 'success', 'message' => __('core:addresses.proved', ['host' => $domain->host])]);

        return back();
    }

    public function primary(Request $request, Addresses $addresses, string $address): RedirectResponse
    {
        $addresses->makePrimary($address, $this->currentUser($request));

        return back();
    }

    public function destroy(Request $request, Addresses $addresses, string $address): RedirectResponse
    {
        $addresses->remove($address, $request->getHost(), $this->currentUser($request));

        return back();
    }
}
