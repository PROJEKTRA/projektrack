<?php

use Illuminate\Support\Facades\Vite;

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

/*
 * The one page of the installer that is no Blade template: a template is
 * compiled into a folder of storage, and this page says that storage cannot
 * be written.
 *
 * @var App\Installation\InstallerText $text
 */
?>
<!DOCTYPE html>
<html lang="<?= e($text->locale()) ?>" dir="<?= e($text->direction()) ?>">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="robots" content="noindex, nofollow, noarchive, nosnippet, noimageindex">
        <title><?= e($text->get('core:installer.server_title')) ?></title>
        <style nonce="<?= e(Vite::cspNonce()) ?>"><?= e($text::asset('css/installer.css')) ?></style>
    </head>
    <body>
        <main>
            <h1><?= e($text->get('core:installer.server_title')) ?></h1>
            <p><?= e($text->get('core:installer.server_folder', ['folder' => 'storage/app'])) ?></p>
            <p><a class="button" href="/install"><?= e($text->get('core:installer.again')) ?></a></p>
        </main>
    </body>
</html>
