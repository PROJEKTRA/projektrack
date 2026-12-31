<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Http\Middleware;

use App\Http\Controllers\InstallerController;
use App\Installation\Installation;
use Closure;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Http\Response as Page;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Before anything is installed the pages of the installer answer every
 * request (S-1874), as nothing else can: there is no key, no database and no
 * session. They are no routes, so afterwards their address is unknown like
 * any other.
 */
final class OfferInstaller
{
    public function __construct(private readonly Installation $installation, private readonly Application $app) {}

    public function handle(Request $request, Closure $next): Response
    {
        if ($this->installation->open()) {
            return $this->app->make(InstallerController::class)($request);
        }
        if ($this->installation->lost() && ! $request->is('health')) {
            // Nothing can answer without the settings: every address is an unknown one, that of the installer too.
            Log::error('The file .env is missing. Put it back from the copy you keep.');

            return new Page('Not Found', 404, ['Content-Type' => 'text/plain; charset=UTF-8']);
        }

        /** @var Response $response */
        $response = $next($request);

        return $response;
    }
}
