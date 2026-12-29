<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Http\Controllers;

use App\I18n\Locales;
use App\I18n\Strings;
use App\I18n\TenantLanguages;
use Illuminate\Http\JsonResponse;

/**
 * Serves the resolved strings for one locale chain as a versioned bundle
 * (S-0916). A bundle for the current version never changes, so the browser
 * may keep it; an outdated version is answered with the current strings and
 * must not be cached.
 *
 * Shipped core strings are not secret: that route is public so sign-in pages
 * can use it, and it runs without a session. The texts of the modules would
 * tell which modules an installation has, so they come from a second route
 * for signed-in people only (BL-033). The tenant comes from the host, so a
 * tenant's own languages (S-0921) are served on its own address only.
 */
final class StringBundleController
{
    public function __invoke(string $chain, string $version, TenantLanguages $languages, Strings $strings, bool $modules = false, bool $portal = false): JsonResponse
    {
        $locales = $languages->locales();
        $requested = explode('.', $chain);

        foreach ($requested as $locale) {
            abort_unless($locales->isKnown($locale) && Locales::normalize($locale) === $locale, 404);
        }

        $canonical = $locales->chain(...$requested);
        abort_unless($canonical === $requested, 404);

        $bundle = $strings->bundle($canonical, $modules, $portal);
        $current = $bundle['version'] === $version;

        // Texts after sign-in: the browser asks again each time (max-age=0 keeps
        // EnsureSessionIsValid from turning it into no-store), and the ETag
        // keeps that cheap. Never kept for a year like the public bundle (BL-033).
        if ($modules || $portal) {
            if ($current && request()->header('If-None-Match') === '"'.$bundle['version'].'"') {
                return response()->json([], 304)->setEtag($bundle['version'])->header('Cache-Control', 'private, no-cache, max-age=0');
            }

            return response()
                ->json($bundle, 200, [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
                ->setEtag($bundle['version'])
                ->header('Cache-Control', $current ? 'private, no-cache, max-age=0' : 'no-store');
        }

        return response()
            ->json($bundle, 200, [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
            ->header('Cache-Control', $current ? 'private, max-age=31536000, immutable' : 'no-store');
    }
}
