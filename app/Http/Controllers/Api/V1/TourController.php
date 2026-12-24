<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Http\Controllers\Api\V1;

use App\Api\ApiOperation;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The short product tour of the token user (S-1714). */
class TourController extends Controller
{
    #[ApiOperation(
        summary: 'Remember that the token user finished or skipped the product tour, so it no longer starts by itself. Answers the first time it was remembered.',
        scope: 'core:write',
        response: ['type' => 'object', 'required' => ['seen_at'], 'properties' => ['seen_at' => ['type' => 'string', 'format' => 'date-time']]],
    )]
    public function store(Request $request): JsonResponse
    {
        return response()->json(['seen_at' => $this->currentUser($request)->rememberTour()->toIso8601String()]);
    }
}
