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
     * S-1883: "off" lets everybody sign in from everywhere again, whatever the companies chose under
     * Admin > Sign-in networks. For the day the office gets another address; the system check warns until it is gone.
     */
    'sign_in_addresses' => (string) env('SIGN_IN_ADDRESSES', 'on'),

    /*
     * S-1950: the networks between the proxies and the application (ranges, comma-separated); compose.yaml sets it. No
     * visitor lives there: who comes with such an address was handed on by the gateway, and so was everybody else.
     */
    'proxy_networks' => (string) env('PROXY_NETWORKS', ''),

    /*
     * S-1838: the validator for e-invoices the operator runs beside Projektrack (ADR-0008), for example
     * http://127.0.0.1:8081. Every e-invoice is sent there before it is issued. Empty: only the own checks.
     */
    'einvoice_check_url' => env('KOSIT_VALIDATOR_URL', ''),

    /*
     * S-1777: secret of the operator's web server, which asks /certificate?key=...&domain=... before it gets
     * a certificate for an own address of an organization. Empty: that address is not found.
     */
    'certificate_key' => env('CERTIFICATE_KEY', ''),

    /*
     * S-1823: sellers whose rules for a down payment and its final invoice are settled, country => VAT status.
     * Not a choice of the operator: an accountant has to confirm the form and the tax for each other one first
     * (docs/decisions/open-tax-questions.md).
     */
    'down_payments' => ['BA' => ['not_registered']],

    /*
     * S-1776: companies open their workspace themselves, at https://<domain>/signup. Each gets an address of its
     * own below that domain. Empty: off, the page is not found. The domain must not be the address of a workspace.
     */
    'sign_up' => [
        'domain' => env('SIGNUP_DOMAIN', ''),
        'people' => (int) env('SIGNUP_PEOPLE', 3),
        // Workspaces opened in a day over the whole installation, and ten times as many mails.
        'per_day' => (int) env('SIGNUP_PER_DAY', 20),
        // Pages with the terms and the data processing agreement. The person must accept what is named here.
        'terms_url' => env('SIGNUP_TERMS_URL', ''),
        'processing_url' => env('SIGNUP_PROCESSING_URL', ''),
    ],

];
