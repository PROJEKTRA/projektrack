<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Http\Middleware;

use App\Auth\Confirmation;
use Closure;
use Illuminate\Auth\Middleware\RequirePassword;
use Illuminate\Contracts\Routing\ResponseFactory;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;

/**
 * What the container gives for RequirePassword (S-1712): the protected areas stay open for the
 * company's grace period, sliding with each protected action and bounded (App\Auth\Confirmation).
 * Routes keep naming RequirePassword or "password.confirm". The routes of two-factor sign-in, and
 * any route with a window of its own, keep the fixed window counted from the confirmation.
 */
class RequireRecentConfirmation extends RequirePassword
{
    protected bool $signInCounts = true;

    public function __construct(ResponseFactory $responses, UrlGenerator $urls, private readonly Confirmation $confirmation)
    {
        $timeout = config('auth.password_timeout');

        parent::__construct($responses, $urls, is_numeric($timeout) ? (int) $timeout : null);
    }

    /**
     * A save from a page of the application keeps what was typed: after the period the question comes
     * on the page itself (ConfirmAgain.vue), as for a sensitive action, not on a page of its own.
     *
     * @param  Request  $request
     * @param  string|null  $redirectToRoute
     * @param  string|int|null  $passwordTimeoutSeconds
     */
    public function handle($request, Closure $next, $redirectToRoute = null, $passwordTimeoutSeconds = null): mixed
    {
        $route = $request->route();
        $ownRule = $passwordTimeoutSeconds !== null || ($route instanceof Route && str_starts_with((string) $route->getName(), 'two-factor.'));
        if ($ownRule || $request->isMethodSafe() || ! $request->hasHeader('X-Inertia')) {
            return parent::handle($request, $next, $redirectToRoute, $passwordTimeoutSeconds);
        }
        if (! $this->shouldConfirmPassword($request)) {
            return $next($request);
        }

        return back()->withErrors(Confirmation::question($request, $this->confirmation->asked($request->session()) ?? 'area'));
    }

    /**
     * @param  Request  $request
     * @param  int|null  $passwordTimeoutSeconds
     */
    protected function shouldConfirmPassword($request, $passwordTimeoutSeconds = null): bool
    {
        $route = $request->route();
        $session = $request->session();

        if ($passwordTimeoutSeconds !== null || ($route instanceof Route && str_starts_with((string) $route->getName(), 'two-factor.'))) {
            $asks = parent::shouldConfirmPassword($request, $passwordTimeoutSeconds);
        } else {
            $asks = ! $this->confirmation->isOpen($session, $this->signInCounts);

            if (! $asks) {
                $this->confirmation->slide($session);
            }
        }

        // One confirmation then serves the area and the sensitive action on it.
        // A request that needs no sensitive question itself leaves no ticket behind for one that does.
        if ($asks) {
            $this->confirmation->ask($session, app(RequireFreshConfirmation::class)->asks($request) ? Confirmation::subject($route) : null);
        }

        return $asks;
    }
}
