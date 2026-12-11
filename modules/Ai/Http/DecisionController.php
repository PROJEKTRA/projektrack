<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Ai\Http;

use App\Ai\Gateway;
use App\Api\ApiOperation;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Ai\Domain\AiRequest;

/** What a person did with a proposal they asked for (PRD-AI-04). */
class DecisionController extends Controller
{
    public function web(Request $request, string $asked, Gateway $gateway): JsonResponse
    {
        return $this->decide($request, $asked, $gateway);
    }

    #[ApiOperation(summary: 'Say whether a proposal the owner of the token asked for was taken', scope: 'ai:write', permission: null, response: ['decided' => 'boolean'], request: ['accepted' => 'boolean'], tag: 'ai')]
    public function api(Request $request, string $asked, Gateway $gateway): JsonResponse
    {
        return $this->decide($request, $asked, $gateway);
    }

    private function decide(Request $request, string $asked, Gateway $gateway): JsonResponse
    {
        $request->validate(['accepted' => ['required', 'boolean']]);
        $user = $this->currentUser($request);
        // What a rule asked for is decided where the rule asks for approval.
        $found = AiRequest::query()->where('user_id', $user->id)->whereNull('rule_id')->findOrFail($asked);
        $gateway->decided($found->id, $request->boolean('accepted'), $user->id);

        return response()->json(['decided' => true]);
    }
}
