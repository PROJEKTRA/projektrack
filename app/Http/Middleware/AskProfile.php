<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * An invited person checks name, language and time zone once, before anything else (S-1790). A courtesy,
 * no protection: only opening a page leads there, and a password that has to be changed comes first.
 */
class AskProfile
{
    private const array PASSED = ['start.*', 'brand.*', 'strings.signed_in', 'verification.*', 'password.*', 'oauth.*', 'sso.*'];

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if ($user instanceof User && $user->asks_profile && ! $user->must_change_password && $request->isMethod('GET') && ! $request->expectsJson() && ! $request->routeIs(...self::PASSED)) {
            return redirect()->guest(route('start.edit'));
        }

        /** @var Response $response */
        $response = $next($request);

        return $response;
    }
}
