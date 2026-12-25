<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

return [

    // Only on the licensor's own instance: modules of the edition "vendor".
    'vendor_instance' => (bool) env('VENDOR_INSTANCE', false),

    // Where this installation orders licenses: the address of the licensor for
    // orders by e-mail, and the page for buying online. Empty: not offered.
    'order_email' => env('LICENSE_ORDER_EMAIL'),
    'buy_url' => env('LICENSE_BUY_URL'),

    // Licensor only: merchant of record for licenses sold online. Empty: nothing is sold online.
    'polar' => [
        'access_token' => env('POLAR_ACCESS_TOKEN'),
        'webhook_secret' => env('POLAR_WEBHOOK_SECRET'),
        'sandbox' => (bool) env('POLAR_SANDBOX', false),
    ],

    // Licensor only: signs licenses on this instance. Empty: they are signed offline (docs/admin/licensing.md).
    'signing' => [
        'key_file' => env('LICENSE_SIGNING_KEY_FILE'),
        'passphrase' => env('LICENSE_SIGNING_PASSPHRASE'),
    ],

];
