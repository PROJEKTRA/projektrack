<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Http\Controllers\Admin;

use App\Api\ApiOperation;
use App\Auth\AllowedNetworks;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** Admin > Sign-in networks (S-1883): from where people of the company get in. */
class SignInNetworkController extends Controller
{
    public function index(Request $request, AllowedNetworks $networks): Response
    {
        return Inertia::render('admin/SignInNetworks', [
            'networks' => $networks->list(),
            'own' => AllowedNetworks::address($request),
            'suggested' => AllowedNetworks::suggested($request),
            'hidden' => AllowedNetworks::hidden($request),
            'internal' => AllowedNetworks::internal($request),
            'off' => AllowedNetworks::switchedOff(),
        ]);
    }

    public function update(Request $request, AllowedNetworks $networks): RedirectResponse
    {
        $networks->save($request->array('networks'), $this->currentUser($request), $request, $request->boolean('internal'));
        Inertia::flash('toast', ['type' => 'success', 'message' => __('core:sign_in_networks.saved')]);

        return back();
    }

    #[ApiOperation(
        summary: 'The networks people of the company may sign in from; an empty list means from everywhere. It holds for tokens and apps as well: their requests from elsewhere are refused (403). It is changed by a person on its page only.',
        scope: 'core:admin',
        permission: 'core.settings.manage',
        response: ['type' => 'object', 'required' => ['data', 'switched_off'], 'properties' => [
            'data' => ['type' => 'array', 'items' => ['type' => 'object', 'required' => ['network', 'name'], 'properties' => ['network' => ['type' => 'string', 'description' => 'An address, or a range as in 203.0.113.0/24.'], 'name' => ['type' => 'string']]]],
            'switched_off' => ['type' => 'boolean', 'description' => 'The operator switched the list off for the whole installation (SIGN_IN_ADDRESSES).'],
        ]],
    )]
    public function show(AllowedNetworks $networks): JsonResponse
    {
        return response()->json(['data' => $networks->list(), 'switched_off' => AllowedNetworks::switchedOff()]);
    }
}
