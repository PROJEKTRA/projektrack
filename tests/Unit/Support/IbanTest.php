<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Support\Iban;

it('accepts the example IBANs of several countries, with spaces and in lower case', function (string $iban) {
    expect(Iban::valid($iban))->toBeTrue();
})->with(['DE89 3704 0044 0532 0130 00', 'de89370400440532013000', 'GB82 WEST 1234 5698 7654 32', 'AT61 1904 3002 3457 3201', 'BA39 1290 0794 0102 8494', 'HR12 1001 0051 8630 0016 0']);

it('refuses a wrong check digit, a wrong length, a wrong shape and an empty value', function (string $iban) {
    expect(Iban::valid($iban))->toBeFalse();
})->with(['DE89 3704 0044 0532 0130 01', 'DE89 3704 0044 0532 0130', 'DE00 0000', '1234', '', 'DE89-3704-0044-0532-0130-00']);

it('gives the plain form to store and compare', function () {
    expect(Iban::plain(' de89 3704 0044 0532 0130 00 '))->toBe('DE89370400440532013000');
});
