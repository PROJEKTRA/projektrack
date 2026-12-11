<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Http\Controllers;

use App\Search\Search;
use App\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The command palette asks here (S-0914). The words come in the body, so no log of addresses holds them. */
class SearchController extends Controller
{
    public function __invoke(Request $request, Search $search, TenantContext $tenant): JsonResponse
    {
        $request->validate(['words' => ['nullable', 'string', 'max:100']]);
        $user = $this->currentUser($request);

        return response()->json([
            'groups' => $search->for($user, $request->string('words')->trim()->toString()),
            'today' => now($user->timezone ?? $tenant->current()->timezone)->toDateString(),
        ]);
    }
}
