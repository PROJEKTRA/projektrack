<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\AutomationPro\Http;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Modules\AutomationPro\Domain\Connections;

/**
 * Where other systems call (PRD-AUTO-01). The token in the address is the key,
 * with a signature where the connection asks for one; the answer says nothing
 * but that it arrived.
 */
class HookController extends Controller
{
    private const int MAX_BYTES = 65536;

    public function __invoke(Request $request, string $token, Connections $connections): Response
    {
        abort_if(strlen($request->getContent()) > self::MAX_BYTES, 413);
        abort_unless($connections->called($token, $request->isJson() ? $request->json()->all() : $request->request->all(), $request->getContent(), (string) $request->header('X-Signature')), 404);

        return response()->noContent();
    }
}
