<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * BL-039: plain HTTP goes to HTTPS whenever APP_URL is https, also on plain
 * hosting where no web server rule does it. Runs after the tenant is resolved,
 * so it only ever redirects to a known host, and after TrustProxies.
 */
class RedirectToHttps
{
    /** The health check runs inside the server over plain HTTP. */
    private const array PLAIN_PATHS = ['health'];

    public function handle(Request $request, Closure $next): Response
    {
        $url = config('app.url');
        if (is_string($url) && str_starts_with($url, 'https://')
            && ! $request->isSecure()
            // A TLS proxy that is not configured in TRUSTED_PROXIES would otherwise
            // loop. The header only spares its sender a redirect; HTTPS is not believed.
            && strtolower((string) $request->headers->get('X-Forwarded-Proto')) !== 'https'
            && ! in_array($request->path(), self::PLAIN_PATHS, true)) {
            $status = in_array($request->getMethod(), ['GET', 'HEAD'], true) ? 301 : 308;

            // The port comes from APP_URL, never from the Host header.
            $port = parse_url($url, PHP_URL_PORT);

            return redirect()->to('https://'.$request->getHost().(is_int($port) ? ':'.$port : '').$request->getRequestUri(), $status);
        }

        /** @var Response $response */
        $response = $next($request);

        return $response;
    }
}
