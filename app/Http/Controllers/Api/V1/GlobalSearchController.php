<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Http\Controllers\Api\V1;

use App\Api\ApiOperation;
use App\Http\Controllers\Controller;
use App\Search\GlobalSearch;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The global search over the API (PRD-CORE-08): a group only for a token that holds the read scope of its module.
 */
class GlobalSearchController extends Controller
{
    #[ApiOperation(
        summary: 'Customers, projects and tasks the token user may open, matching "q" (2 to 100 characters), at most 8 per group; a group needs the read scope of its module.',
        scope: 'core:read',
        response: [
            'type' => 'object',
            'required' => ['groups'],
            'properties' => [
                'groups' => ['type' => 'array', 'items' => [
                    'type' => 'object',
                    'required' => ['key', 'label', 'hits'],
                    'properties' => [
                        'key' => ['type' => 'string'],
                        'label' => ['type' => 'string'],
                        'hits' => ['type' => 'array', 'items' => [
                            'type' => 'object',
                            'required' => ['id', 'title', 'code', 'url'],
                            'properties' => [
                                'id' => ['type' => 'string'],
                                'title' => ['type' => 'string'],
                                'code' => ['type' => ['string', 'null']],
                                'url' => ['type' => 'string'],
                            ],
                        ]],
                    ],
                ]],
            ],
        ],
    )]
    public function index(Request $request, GlobalSearch $search): JsonResponse
    {
        $user = $this->currentUser($request);
        $term = $request->query('q');

        return response()->json(['groups' => $search->run($user, is_string($term) ? $term : '', fn (string $scope): bool => $user->tokenCan($scope))]);
    }
}
