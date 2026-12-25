<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Http\Middleware\SetSecurityHeaders;

/*
 * S-1769: where to report a security problem of this installation. Only the
 * operator's own address, nothing about the product.
 */

it('gives the address of the operator and until when it holds, and nothing about the product', function (string $contact, string $line) {
    $this->travelTo('2026-12-28 09:00:00');
    config(['projektrack.security_contact' => $contact]);
    $answer = $this->get('/.well-known/security.txt')->assertOk()->assertHeader('Content-Type', 'text/plain; charset=UTF-8')->assertHeader('X-Robots-Tag', SetSecurityHeaders::ROBOTS);

    expect((string) $answer->getContent())->toBe("Contact: {$line}\nExpires: 2027-01-27T09:00:00Z\n")
        ->and($answer->headers->getCookies())->toBe([]);
})->with([
    'an e-mail address' => ['security@customer.example.test', 'mailto:security@customer.example.test'],
    'a page' => ['https://customer.example.test/report', 'https://customer.example.test/report'],
]);

it('is not found without an address, or with something that is none', function (string $contact) {
    config(['projektrack.security_contact' => $contact]);
    $unknown = $this->get('/.well-known/unknown')->assertNotFound();
    $answer = $this->get('/.well-known/security.txt')->assertNotFound();

    expect($answer->headers->get('Content-Type'))->toBe($unknown->headers->get('Content-Type'));
})->with(['', 'http://customer.example.test/report', 'call us', "https://customer.example.test/\nPolicy: x", 'javascript:alert(1)']);
