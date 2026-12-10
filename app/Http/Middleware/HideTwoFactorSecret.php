<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Http\Middleware;

use App\Auth\TwoFactor\TwoFactorController;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The secret and QR code of the authenticator app are shown only while it is
 * being set up. Once confirmed, the password alone must not reveal them, or
 * the second factor would be worth no more than the password (SEC-52). Nor is
 * there anything left to confirm: the step would only serve to guess codes
 * (SEC-62). An unconfirmed setup is open only to the session that started it
 * with the password (SEC-61).
 */
class HideTwoFactorSecret
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        abort_if($request->routeIs('two-factor.secret-key', 'two-factor.qr-code', 'two-factor.confirm') && $user instanceof User
            && ($user->hasEnabledTwoFactorAuthentication() || ! TwoFactorController::startedHere($user, $request->session())), 403);

        /** @var Response $response */
        $response = $next($request);

        return $response;
    }
}
