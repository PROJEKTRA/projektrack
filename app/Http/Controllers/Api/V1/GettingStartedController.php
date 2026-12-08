<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Http\Controllers\Api\V1;

use App\Api\ApiOperation;
use App\Dashboard\Dashboard;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Skip a step of "Getting started" for the tenant, or undo that (S-0936).
 */
class GettingStartedController extends Controller
{
    private const array REQUEST = ['type' => 'object', 'required' => ['step'], 'properties' => ['step' => ['type' => 'string', 'maxLength' => 120, 'description' => 'String key of the step, as "label" in the response']]];

    private const array RESPONSE = [
        'type' => 'object',
        'required' => ['data'],
        'properties' => [
            'data' => ['type' => 'array', 'items' => [
                'type' => 'object',
                'required' => ['label', 'href', 'done', 'skipped'],
                'properties' => ['label' => ['type' => 'string'], 'href' => ['type' => 'string'], 'done' => ['type' => 'boolean'], 'skipped' => ['type' => 'boolean']],
            ]],
        ],
    ];

    #[ApiOperation(summary: 'Skip a step of "Getting started" for the whole tenant; a skipped step counts as done. Answers the steps.', scope: 'core:admin', permission: 'core.settings.manage', response: self::RESPONSE, request: self::REQUEST)]
    public function skip(Request $request, Dashboard $dashboard): JsonResponse
    {
        $dashboard->skip($this->step($request), true, $this->currentUser($request));

        return response()->json(['data' => $dashboard->steps()]);
    }

    #[ApiOperation(summary: 'Undo skipping a step of "Getting started". Answers the steps.', scope: 'core:admin', permission: 'core.settings.manage', response: self::RESPONSE, request: self::REQUEST)]
    public function undo(Request $request, Dashboard $dashboard): JsonResponse
    {
        $dashboard->skip($this->step($request), false, $this->currentUser($request));

        return response()->json(['data' => $dashboard->steps()]);
    }

    private function step(Request $request): string
    {
        $request->validate(['step' => ['required', 'string', 'max:120']]);

        return $request->string('step')->toString();
    }
}
