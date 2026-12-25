<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Http\Middleware;

use App\Tenancy\SignUps;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Not found at the address of a workspace, before anything else is checked (S-1776). */
final class SignUpHost
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless(SignUps::at($request->getHost()), 404);

        /** @var Response $response */
        $response = $next($request);

        return $response;
    }
}
