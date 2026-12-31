<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Http\Middleware;

use App\Auth\AllowedNetworks;
use App\Auth\Sessions;
use App\Authorization\UserType;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * Signs out a session that was ended elsewhere (other sessions signed out,
 * password changed or reset) or that passed the absolute lifetime (S-0903).
 */
final class EnsureSessionIsValid
{
    public function __construct(private readonly Sessions $sessions) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        // A technical account has no session at all (S-1990).
        if ($user instanceof User && $request->hasSession() && ($user->user_type === UserType::Service || ! $this->sessions->isValid($request->session(), $user))) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
            Inertia::clearHistory();

            return redirect()->guest(route('login'));
        }

        // Out of the office with an open session: asked to sign in again (S-1883). Only this device; a page without
        // an account, such as a shared link, opens as for anybody.
        if ($user instanceof User && $request->hasSession() && ! app(AllowedNetworks::class)->admits($user, $request)) {
            Auth::guard('web')->logoutCurrentDevice();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
            Inertia::clearHistory();
            if (! in_array('access:public', $request->route()?->gatherMiddleware() ?? [], true)) {
                return redirect()->guest(route('login'));
            }
        }

        /** @var Response $response */
        $response = $next($request);

        // Nothing of a signed-in person stays in a browser after sign-out;
        // files with an own lifetime (strings, logo) keep it.
        if ($request->user() instanceof User && ! $response->headers->hasCacheControlDirective('max-age')) {
            $response->headers->set('Cache-Control', 'private, no-store');
        }

        return $response;
    }
}
