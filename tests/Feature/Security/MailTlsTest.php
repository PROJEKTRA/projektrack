<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Illuminate\Mail\MailManager;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;

/*
 * SEC-28: a mail server on port 587 (STARTTLS) must not fall back to plain
 * text when the STARTTLS offer is stripped on the way: the SMTP password and
 * the setup links would travel readable. MAIL_REQUIRE_TLS=true refuses that.
 */

/** The mail configuration as config/mail.php builds it from the given environment. */
function mailConfigWith(?string $requireTls): array
{
    $set = static function (?string $value): void {
        if ($value === null) {
            putenv('MAIL_REQUIRE_TLS');
            unset($_ENV['MAIL_REQUIRE_TLS'], $_SERVER['MAIL_REQUIRE_TLS']);

            return;
        }
        putenv('MAIL_REQUIRE_TLS='.$value);
        $_ENV['MAIL_REQUIRE_TLS'] = $_SERVER['MAIL_REQUIRE_TLS'] = $value;
    };

    $set($requireTls);
    try {
        return require base_path('config/mail.php');
    } finally {
        $set(null);
    }
}

/** The SMTP transport the application builds for port 587. */
function smtpTransportWith(array $smtp): EsmtpTransport
{
    config(['mail.mailers.smtp' => array_merge($smtp, ['scheme' => 'smtp', 'host' => 'mail.example.test', 'port' => 587])]);
    $manager = new MailManager(app());
    $transport = $manager->mailer('smtp')->getSymfonyTransport();
    expect($transport)->toBeInstanceOf(EsmtpTransport::class);

    return $transport;
}

it('refuses a mail server without TLS when MAIL_REQUIRE_TLS is set', function () {
    $smtp = mailConfigWith('true')['mailers']['smtp'];

    expect($smtp['require_tls'] ?? null)->toBeTrue()
        ->and(smtpTransportWith($smtp)->isTlsRequired())->toBeTrue();
});

it('keeps plain SMTP for development unless MAIL_REQUIRE_TLS is set', function () {
    $smtp = mailConfigWith(null)['mailers']['smtp'];

    expect($smtp['require_tls'] ?? null)->toBeFalse()
        ->and(smtpTransportWith($smtp)->isTlsRequired())->toBeFalse();
});

it('requires TLS in every installation the release writes', function () {
    expect(file_get_contents(base_path('deploy/docker/setup.sh')))->toContain("\nMAIL_REQUIRE_TLS=true\n")
        ->and(file_get_contents(base_path('deploy/docker/compose.yaml')))->toContain('MAIL_REQUIRE_TLS: ${MAIL_REQUIRE_TLS:-true}')
        ->and(file_get_contents(base_path('deploy/amp/env.example')))->toContain("\nMAIL_REQUIRE_TLS=true\n");
});
