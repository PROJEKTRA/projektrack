<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Http\Middleware;

use App\Models\Tenant;
use App\Tenancy\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * S-1743: the data reset exists only where the operator named this company and the instance holds no
 * other. Runs before sign-in, so nothing tells a visitor that the page is there.
 */
final class DataResetEnabled
{
    public function __construct(private readonly TenantContext $tenant) {}

    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        $named = config()->string('projektrack.data_reset.company', '');
        abort_unless($named !== '' && $this->tenant->has() && $this->tenant->current()->slug === $named && Tenant::query()->count() === 1, 404);

        $response = $next($request);
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }
}
