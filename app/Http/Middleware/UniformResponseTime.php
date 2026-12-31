<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Http\Middleware;

use App\SharedLinks\SharedLinks;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Timebox;
use Symfony\Component\HttpFoundation\Response;

/**
 * Answers requests that could reveal whether an account exists after the same
 * minimum time (S-0903, security baseline: account enumeration). Sign-in has
 * its own guard (App\Auth\AuthenticateUser); this covers the reset link form,
 * the page the link opens and the new password sent from it (SEC-36).
 */
final class UniformResponseTime
{
    /** Route names answered after a fixed minimum time. */
    public const array ROUTES = ['password.email', 'password.reset', 'password.update'];

    public const int MICROSECONDS = 400_000;

    /** Tries per minute and address on the page of a reset link and the new password. */
    public const int RESET_TRIES = 20;

    public function handle(Request $request, Closure $next): Response
    {
        $pass = function () use ($request, $next): Response {
            /** @var Response $response */
            $response = $next($request);

            return $response;
        };

        if (! $request->routeIs(...self::ROUTES)) {
            return $pass();
        }
        // Few tries per address, so the page is no cheap probe and no source of hash work (SEC-37).
        if ($request->routeIs('password.reset', 'password.update')) {
            $key = 'password-reset:'.SharedLinks::limitKey($request->ip());
            if (RateLimiter::tooManyAttempts($key, self::RESET_TRIES)) {
                abort(429);
            }
            RateLimiter::hit($key, 60);
        }

        /** @var Response $response */
        $response = (new Timebox)->call(fn (): Response => $pass(), self::MICROSECONDS);

        return $response;
    }
}
