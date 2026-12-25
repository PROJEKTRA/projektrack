<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Http\Controllers;

use Illuminate\Http\Response;

/**
 * Where to report a security problem of this installation (S-1769, RFC 9116):
 * the address the operator set (SECURITY_CONTACT), never product or version.
 * Without a session or cookies; without an address like any unknown path.
 */
final class SecurityTxtController extends Controller
{
    public function __invoke(): Response
    {
        $contact = config()->string('projektrack.security_contact', '');
        $line = match (true) {
            filter_var($contact, FILTER_VALIDATE_EMAIL) !== false => "mailto:{$contact}",
            str_starts_with($contact, 'https://') && filter_var($contact, FILTER_VALIDATE_URL) !== false => $contact,
            default => abort(404),
        };

        return new Response("Contact: {$line}\nExpires: ".now()->addDays(30)->toIso8601ZuluString()."\n", 200, ['Content-Type' => 'text/plain; charset=UTF-8']);
    }
}
