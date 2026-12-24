<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The person finished or skipped the short product tour (S-1714). Own account only. */
class TourController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        return response()->json(['seen_at' => $this->currentUser($request)->rememberTour()->toIso8601String()]);
    }
}
