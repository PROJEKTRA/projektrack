<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Http\Controllers;

use App\Branding\Brand;
use App\Files\FileStore;
use App\Models\StoredFile;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The icon of the browser tab of the tenant (S-1726). Public like the logo, because the
 * tab shows it before sign-in; only the current icon of the host's tenant is served.
 */
class BrandFaviconController extends Controller
{
    public function __invoke(Brand $brand, FileStore $files, string $version): StreamedResponse
    {
        $current = $brand->current()['faviconFileId'];
        abort_unless($current !== null && hash_equals($current, $version), 404);

        $response = $files->download(StoredFile::query()->findOrFail($current), inline: true, name: 'icon');
        $response->headers->set('Cache-Control', 'public, max-age=86400');

        return $response;
    }
}
