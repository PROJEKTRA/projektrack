<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

/*
 * File uploads (S-0909, security baseline section 4). Each context allows
 * content types detected from the bytes, the file name endings that belong
 * to them and a size limit. Anything else (SVG, HTML, scripts, archives,
 * executables) is refused.
 */
return [

    // Private disk outside the web root (config/filesystems.php "local").
    'disk' => 'local',

    // Images are decoded to re-encode them: refuse sizes that would exhaust memory.
    'max_pixels' => (int) env('UPLOAD_MAX_PIXELS', 40_000_000),
    'max_side' => (int) env('UPLOAD_MAX_SIDE', 10_000),

    // Storage quotas, so one user or tenant cannot fill the disk.
    'quota_tenant_mb' => (int) env('UPLOAD_QUOTA_TENANT_MB', 10_240),
    // A workspace that opened itself and pays nothing (SIGNUP_DOMAIN).
    'quota_free_mb' => (int) env('UPLOAD_QUOTA_FREE_MB', 1_024),
    // Per cent of it that files of customers in the service desk may take, by portal and by mail (S-1992).
    'portal_share' => (int) env('UPLOAD_PORTAL_SHARE', 50),
    'quota_user_daily_mb' => (int) env('UPLOAD_QUOTA_USER_DAILY_MB', 500),

    // ClamAV daemon that every upload is passed to before it is stored, for example tcp://clamav:3310 or
    // unix:///var/run/clamav/clamd.ctl. Empty: no scan (scan_status = skipped). With an address, an infected
    // file and a scanner that cannot be reached both refuse the upload. Set `AlertExceedsMax yes` and
    // `StreamMaxLength 26M` in clamd.conf: by default clamd calls a file over its limits clean.
    'clamd' => (string) env('UPLOAD_CLAMD', ''),
    'clamd_timeout' => (int) env('UPLOAD_CLAMD_TIMEOUT', 10),
    // Seconds one check of the mailbox of e-invoices or one rescan of stored files may take in all; what is left waits for the next run.
    'scan_budget' => (int) env('UPLOAD_SCAN_BUDGET', 120),

    // Signed download links expire after this many minutes.
    'link_minutes' => (int) env('UPLOAD_LINK_MINUTES', 5),

    'contexts' => [
        'attachments' => [
            'max_kb' => 25 * 1024,
            'types' => [
                'application/pdf' => ['pdf'],
                'image/png' => ['png'],
                'image/jpeg' => ['jpg', 'jpeg'],
                'image/webp' => ['webp'],
                'text/plain' => ['txt', 'csv'],
                'text/csv' => ['csv'],
                'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => ['xlsx'],
                'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => ['docx'],
            ],
        ],
        // An extra file sent with an invoice, such as a timesheet (GS-09).
        'mail_attachments' => [
            'max_kb' => 10 * 1024,
            'types' => [
                'application/pdf' => ['pdf'],
                'image/png' => ['png'],
                'image/jpeg' => ['jpg', 'jpeg'],
                'text/plain' => ['csv'],
                'text/csv' => ['csv'],
                'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => ['xlsx'],
                'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => ['docx'],
            ],
        ],
        // Receipts of expenses (S-0999).
        'receipts' => [
            'max_kb' => 10 * 1024,
            'types' => [
                'application/pdf' => ['pdf'],
                'image/png' => ['png'],
                'image/jpeg' => ['jpg', 'jpeg'],
                'image/webp' => ['webp'],
            ],
        ],
        // Sales tax exemption certificates of customers (PRD-US-02).
        'certificates' => [
            'max_kb' => 10 * 1024,
            'types' => [
                'application/pdf' => ['pdf'],
                'image/png' => ['png'],
                'image/jpeg' => ['jpg', 'jpeg'],
            ],
        ],
        // E-invoices of suppliers, kept byte for byte (PRD-INV-14).
        'incoming_invoices' => [
            'max_kb' => 10 * 1024,
            'types' => [
                'application/pdf' => ['pdf'],
                'text/xml' => ['xml'],
                'application/xml' => ['xml'],
                // Without the optional first line the file looks like text; the reader refuses anything else.
                'text/plain' => ['xml'],
            ],
        ],
        // A document given to the assistant (S-1864): only read, never kept.
        'assistant' => [
            'max_kb' => 10 * 1024,
            'types' => [
                'application/pdf' => ['pdf'],
                'text/plain' => ['txt', 'csv', 'vcf', 'xml'],
                'text/csv' => ['csv'],
                'text/vcard' => ['vcf'],
                'text/x-vcard' => ['vcf'],
                'text/directory' => ['vcf'],
                'text/xml' => ['xml'],
                'application/xml' => ['xml'],
                'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => ['xlsx'],
                'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => ['docx'],
                'image/jpeg' => ['jpg', 'jpeg'],
                'image/png' => ['png'],
                'image/webp' => ['webp'],
            ],
            // Without it a photo would go to the model with the place it was taken at.
            'require_reencode' => true,
        ],
        // Own templates of service reports (S-1850): opened and looked through before they are kept, so the kind of archive does not matter.
        'report_templates' => [
            'max_kb' => 5 * 1024,
            'types' => [
                'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => ['docx'],
                'application/zip' => ['docx'],
                'application/octet-stream' => ['docx'],
            ],
        ],
        // The company's own code to pay an invoice (S-1745): a picture, re-encoded; SVG is never accepted.
        'payment_qr' => [
            'max_kb' => 1024,
            'max_side' => 2000,
            'require_reencode' => true,
            'types' => [
                'image/png' => ['png'],
                'image/jpeg' => ['jpg', 'jpeg'],
            ],
        ],
        // Brand logo (S-0911): small raster images; SVG is never accepted.
        'logos' => [
            'max_kb' => 1024,
            // Every PDF and Word document decodes the logo again: keep it small in pixels (S-0954).
            'max_side' => 1200,
            // Public before sign-in: only re-encoded images, so no metadata (EXIF) is published.
            'require_reencode' => true,
            'types' => [
                'image/png' => ['png'],
                'image/jpeg' => ['jpg', 'jpeg'],
                'image/webp' => ['webp'],
            ],
        ],
        // The icon of the browser tab (S-1726): small raster images, also public and re-encoded.
        'favicons' => [
            'max_kb' => 256,
            'max_side' => 512,
            'require_reencode' => true,
            'types' => [
                'image/png' => ['png'],
                'image/jpeg' => ['jpg', 'jpeg'],
                'image/webp' => ['webp'],
            ],
        ],
        // Bank statements (S-1727): the file as the bank gave it; the content is read by the Bank module, never executed.
        'bank_statements' => [
            'max_kb' => 10 * 1024,
            'types' => [
                'text/xml' => ['xml'],
                'application/xml' => ['xml'],
                // MT940 files have no fixed ending.
                'text/plain' => ['sta', 'mt940', '940', 'txt', 'swi', 'csv'],
                'text/csv' => ['csv'],
            ],
        ],
        'images' => [
            'max_kb' => 5 * 1024,
            'types' => [
                'image/png' => ['png'],
                'image/jpeg' => ['jpg', 'jpeg'],
                'image/webp' => ['webp'],
            ],
        ],
    ],

];
