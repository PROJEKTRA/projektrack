<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\QuoteDrafts\Http;

use App\Api\ApiOperation;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\QuoteDrafts\Domain\Drafter;

class DraftController extends Controller
{
    public function draft(Request $request, string $quote, Drafter $drafter): JsonResponse
    {
        return $this->answer($request, $quote, $drafter);
    }

    #[ApiOperation(summary: 'Propose lines, quantities and texts for a quote from a request, a past quote or both. Nothing is saved, and there are no prices in it: write what is right with PUT /quotes/{quote}.', scope: 'quote_drafts:write', permission: 'quotes.create', response: ['request' => 'string', 'intro' => 'string', 'closing' => 'string', 'lines' => [['kind' => 'string', 'job_role_id' => 'string|null', 'description' => 'string', 'quantity' => 'string', 'unit' => 'string', 'choice' => 'string']]], request: ['request' => 'string|null', 'past' => 'string|null'], tag: 'quotes')]
    public function propose(Request $request, string $quote, Drafter $drafter): JsonResponse
    {
        return $this->answer($request, $quote, $drafter);
    }

    private function answer(Request $request, string $quote, Drafter $drafter): JsonResponse
    {
        $request->validate(['request' => ['nullable', 'required_without:past', 'string', 'max:15000'], 'past' => ['nullable', 'ulid']]);

        return response()->json($drafter->draft($quote, $request->string('request')->toString(), $request->filled('past') ? $request->string('past')->lower()->toString() : null, $this->currentUser($request)));
    }
}
