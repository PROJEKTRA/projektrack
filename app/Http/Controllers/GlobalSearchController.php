<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Http\Controllers;

use App\Search\GlobalSearch;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The search of the command palette (PRD-CORE-08, S-0914): customers, projects
 * and tasks the person may open, a few per group.
 */
class GlobalSearchController extends Controller
{
    public function __invoke(Request $request, GlobalSearch $search): JsonResponse
    {
        $term = $request->query('q');

        return response()->json(['groups' => $search->run($this->currentUser($request), is_string($term) ? $term : '')]);
    }
}
