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
 * A temporary password an administrator set (QA-62): the person reaches only
 * the security page, where they choose an own password, and its steps.
 */
class EnsurePasswordChanged
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user instanceof User
            && $user->must_change_password
            && ! $request->routeIs(...EnsureTwoFactorEnrolled::ENROLLMENT_ROUTES)) {
            abort_if($request->expectsJson(), 403, __('core:settings.security.password.change_required'));

            return redirect()->route('security.edit');
        }

        /** @var Response $response */
        $response = $next($request);

        return $response;
    }
}
