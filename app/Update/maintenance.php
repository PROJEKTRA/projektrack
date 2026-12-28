<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

/*
 * While an update runs this file lies in storage/framework, where
 * public/index.php reads it before anything else (S-1879). Everybody gets the
 * page for maintenance; only the update itself, with its code, gets through
 * and is told which version the web server answers with.
 */
(static function (): void {
    $page = json_decode((string) @file_get_contents(dirname(__DIR__).'/update/page.json'), true);
    $page = is_array($page) ? $page : [];
    $code = $_SERVER['HTTP_X_UPDATE_CODE'] ?? null;
    if (is_string($code) && is_string($page['code'] ?? null) && hash_equals($page['code'], hash('sha256', $code))) {
        // Read as code on purpose: the web server may still hold the old files in its memory.
        $version = @include dirname(__DIR__, 2).'/bootstrap/cache/update-version.php';
        header('X-Update-Version: '.(is_string($version) ? $version : ''));
        if (function_exists('opcache_reset')) {
            @opcache_reset();
        }

        return;
    }
    http_response_code(503);
    header_remove('X-Powered-By');
    header('Retry-After: 60');
    header('Cache-Control: no-store');
    foreach (is_array($page['headers'] ?? null) ? $page['headers'] : ['X-Robots-Tag' => 'noindex, nofollow, noarchive, nosnippet, noimageindex, notranslate', 'Referrer-Policy' => 'no-referrer'] as $name => $value) {
        header($name.': '.(is_string($value) ? $value : ''));
    }
    echo is_string($page['html'] ?? null) ? $page['html'] : '503';
    exit;
})();
