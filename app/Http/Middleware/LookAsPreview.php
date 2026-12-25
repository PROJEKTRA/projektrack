<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Http\Middleware;

use App\Authorization\Preview;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * Pages while somebody looks at the program as a role or person (S-1786): shown with
 * those rights, and nothing can be changed until the preview ends.
 */
final class LookAsPreview
{
    /** Ending it, signing out, and the password or passkey that opens the administration. */
    private const array MAY_CHANGE = ['preview.destroy', 'logout', 'password.confirm.store', 'passkey.confirm.options', 'passkey.confirm'];

    /** Links that act: they join an account, let an app in, or make a file for the bank. */
    private const array ACTING_LINKS = ['sso.connect', 'sso.callback', 'oauth.authorize', 'verification.verify', 'bank.accounts.transfer'];

    public function __construct(private readonly Preview $preview) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $looking = $user instanceof User && $request->hasSession() && $this->preview->apply($request->session(), $user);

        if ($looking && ($request->isMethodSafe() ? $request->routeIs(...self::ACTING_LINKS) : ! $request->routeIs(...self::MAY_CHANGE))) {
            $message = __('core:preview.refused');
            if ($request->expectsJson()) {
                return response()->json(['message' => $message], 403);
            }
            abort_unless($request->hasHeader('X-Inertia'), 403);
            Inertia::flash('toast', ['type' => 'warning', 'message' => $message]);

            // As an error, so that a form stays open with what was typed.
            return back()->withErrors(['preview' => $message]);
        }

        /** @var Response $response */
        $response = $next($request);

        return $response;
    }
}
