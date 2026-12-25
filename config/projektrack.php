<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

return [

    /*
     * S-1743: wiping the data of a company. Off unless the operator names, by its slug, the one company
     * of this instance it is for. Without it the page does not exist.
     */
    'data_reset' => [
        'company' => env('DATA_RESET_COMPANY', ''),
    ],

    /*
     * S-1769: the operator's e-mail address or https page for reports of security problems, shown in
     * /.well-known/security.txt. Empty: that address is not found.
     */
    'security_contact' => env('SECURITY_CONTACT', ''),

    /*
     * S-1777: secret of the operator's web server, which asks /certificate?key=...&domain=... before it gets
     * a certificate for an own address of an organization. Empty: that address is not found.
     */
    'certificate_key' => env('CERTIFICATE_KEY', ''),

];
