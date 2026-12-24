<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Session\Store;
use Symfony\Component\HttpFoundation\Response;

/**
 * Marks requests a page sends on its own beside the person's actions, such as a live preview,
 * a search or the texts, or that take long, such as a proposal of AI: they read the session and never write it (StartSession). So they neither use up nor undo what a save
 * leaves for the next page, a refusal, a notice or the question to confirm (S-1703, S-1712).
 */
class KeepFlash
{
    public function handle(Request $request, Closure $next): Response
    {
        /** @var Response $response */
        $response = $next($request);
        // For the one case that is written: a session that begins with this very request.
        $session = $request->hasSession() ? $request->session() : null;
        if ($session instanceof Store) {
            $session->reflash();
        }

        return $response;
    }

    public static function covers(Request $request): bool
    {
        $route = $request->route();

        return $route instanceof Route && in_array(self::class, $route->gatherMiddleware(), true);
    }
}
