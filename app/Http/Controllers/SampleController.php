<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Http\Controllers;

use App\Api\ApiOperation;
use App\Samples\Samples;
use App\Samples\SamplesInUse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;

/** Sample data in the setup: made in an empty company, and gone again with one click (S-1798). */
class SampleController extends Controller
{
    private const array STATE = ['type' => 'object', 'required' => ['offered', 'names'], 'properties' => ['offered' => ['type' => 'boolean'], 'names' => ['type' => 'array', 'items' => ['type' => 'string']]]];

    public function store(Request $request, Samples $samples): RedirectResponse
    {
        $samples->make($this->currentUser($request));
        Inertia::flash('toast', ['type' => 'success', 'message' => __('core:samples.made')]);

        return to_route('setup');
    }

    public function destroy(Request $request, Samples $samples): RedirectResponse
    {
        try {
            $samples->remove($this->currentUser($request));
            Inertia::flash('toast', ['type' => 'success', 'message' => __('core:samples.removed')]);
        } catch (SamplesInUse $e) {
            Inertia::flash('samplesInUse', ['renamed' => $e->renamed, 'areas' => (object) $e->areas]);
        }

        return to_route('setup');
    }

    #[ApiOperation(summary: 'Whether sample data can be made (only while there is no client and no project), and the names of the sample clients and projects there are.', scope: 'core:admin', permission: 'core.settings.manage', response: self::STATE)]
    public function apiShow(Request $request, Samples $samples): JsonResponse
    {
        return response()->json(['offered' => $samples->offered($this->currentUser($request)), 'names' => $samples->present()]);
    }

    #[ApiOperation(summary: 'Make sample data: three clients, two projects with work packages and fifteen tasks. No people, hours, amounts or documents, and nobody is told. 422 once there is a client or a project.', scope: 'core:admin', permission: 'core.settings.manage', response: self::STATE, status: 201)]
    public function apiStore(Request $request, Samples $samples): JsonResponse
    {
        $samples->make($this->currentUser($request));

        return $this->apiShow($request, $samples)->setStatusCode(201);
    }

    #[ApiOperation(summary: 'Remove all sample data. While something of the company hangs on it, nothing is removed: 409 with the samples that were changed and the number of records by area.', scope: 'core:admin', permission: 'core.settings.manage', response: self::STATE)]
    public function apiDestroy(Request $request, Samples $samples): JsonResponse
    {
        try {
            $samples->remove($this->currentUser($request));
        } catch (SamplesInUse $e) {
            return response()->json(['message' => __('core:samples.in_use'), 'renamed' => $e->renamed, 'areas' => (object) $e->areas], 409);
        }

        return $this->apiShow($request, $samples);
    }
}
