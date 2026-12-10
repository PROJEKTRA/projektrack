<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The page of an invitation link and the password set from it check the
 * invitation tokens (7 days) instead of the reset tokens (60 minutes)
 * (S-0931, BL-071). The tokens live in separate tables, so choosing the
 * broker never makes a token of one kind valid as the other.
 */
final class UseInvitationBroker
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->routeIs('password.reset', 'password.update') && $request->input('invite') === '1') {
            config(['fortify.passwords' => 'invites']);
        }

        /** @var Response $response */
        $response = $next($request);

        return $response;
    }
}
