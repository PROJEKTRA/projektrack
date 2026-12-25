<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Http\Controllers;

use App\Tenancy\SignUps;
use App\Tenancy\TenantResolver;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Whether the operator's web server may get a certificate for an address
 * (S-1777, ADR-0006 section 7): only for one of an active workspace. The key
 * is known to the web server alone; anybody else gets the 404 of an unknown path.
 */
final class CertificateController extends Controller
{
    public function __invoke(Request $request, TenantResolver $tenants): Response
    {
        $key = config()->string('projektrack.certificate_key', '');
        $asked = [$request->query('key'), $request->query('domain')];
        abort_unless($key !== '' && is_string($asked[0]) && hash_equals($key, $asked[0]) && is_string($asked[1])
            && (SignUps::at($asked[1]) || $tenants->forHost($asked[1]) !== null), 404);

        return response('OK', 200, ['Content-Type' => 'text/plain; charset=UTF-8']);
    }
}
