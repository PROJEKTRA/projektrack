<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Http\Middleware;

use App\Authorization\PortalGate;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** An account of a customer reaches the portal and nothing else (S-1970). The API has the same check in GuardApiRequest. */
final readonly class KeepToPortal
{
    public function __construct(private PortalGate $gate) {}

    public function handle(Request $request, Closure $next): Response
    {
        abort_if($this->gate->visitor($request) !== null && ! $this->gate->opens($request), 404);

        /** @var Response $response */
        $response = $next($request);

        return $response;
    }
}
