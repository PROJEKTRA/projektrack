/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { expect, it } from 'vitest';
import { phone } from './phone';

it.each([
    // Read at home, and by a person of another country.
    ['2125550123', 'US', 'en-US', '(212) 555-0123', '+12125550123'],
    ['2125550123', 'US', 'bs-BA', '+1 (212) 555-0123', '+12125550123'],
    ['1-212-555-0123', 'US', 'en-US', '(212) 555-0123', '+12125550123'],
    ['+12125550123', 'BA', 'de-DE', '+1 (212) 555-0123', '+12125550123'],
    ['033123456', 'BA', 'bs', '033 123-456', '+38733123456'],
    ['0038761123456', 'BA', 'bs-BA', '061 123-456', '+38761123456'],
    ['0603123456', 'BA', 'de-DE', '+387 60 312-3456', '+387603123456'],
    ['+49 (0) 30 1234567', 'DE', 'de-DE', '030 1234567', '+49301234567'],
    ['0151/23456789', 'DE', 'en-US', '+49 151 23456789', '+4915123456789'],
    ['06641234567', 'AT', 'de-AT', '0664 1234567', '+436641234567'],
    ['+4311234567', 'AT', 'de-DE', '+43 1 1234567', '+4311234567'],
    // An area whose length nobody knows, and other countries: as typed.
    ['0711 / 12 34 56', 'DE', 'de-DE', '0711 / 12 34 56', '0711123456'],
    ['+44 20 7946 0123', 'GB', 'bs-BA', '+44 20 7946 0123', '+442079460123'],
    ['020 7946 0123', 'GB', 'bs-BA', '020 7946 0123', '02079460123'],
    ['555-0123', 'US', 'en-US', '555-0123', '5550123'],
    ['033 123 456', undefined, 'bs-BA', '033 123 456', '033123456'],
    // Without its area nobody knows where it is (review of 0.29, L2).
    ['4012345', 'DE', 'de-DE', '4012345', '4012345'],
    ['33123456', 'BA', 'bs-BA', '33123456', '33123456'],
    ['6641234567', 'AT', 'de-AT', '6641234567', '6641234567'],
])('writes %s of %s for %s as %s', (typed, country, reader, text, dial) => {
    expect(phone(typed, country, reader)).toEqual({
        text,
        href: `tel:${dial}`,
    });
});

it('keeps a remark or an extension, and calls the number before it', () => {
    expect(phone('033 123 456 (samo ujutro)', 'BA', 'bs-BA')).toEqual({
        text: '033 123 456 (samo ujutro)',
        href: 'tel:+38733123456',
    });
    expect(phone('2125550123 ext. 12', 'US', 'en-US')).toEqual({
        text: '2125550123 ext. 12',
        href: 'tel:+12125550123',
    });
});

it('calls the first of two numbers with a slash between them (review of 0.29, L1)', () => {
    for (const [typed, country, dial] of [
        ['033 123 456 / 061 222 333', 'BA', '+38733123456'],
        ['0151/23456789 / 0170/1234567', 'DE', '+4915123456789'],
        ['0711 / 12 34 56 / 0170 1234567', 'DE', '0711123456'],
        ['212-555-0123 / 212-555-0199', 'US', '+12125550123'],
    ]) {
        expect(phone(typed, country, 'bs-BA')).toEqual({
            text: typed,
            href: `tel:${dial}`,
        });
    }
    // Longer than any number, and nobody can tell where the first one ends.
    expect(phone('033 123 456 061 222 333', 'BA', 'bs-BA')).toEqual({
        text: '033 123 456 061 222 333',
        href: null,
    });
});

it('offers no call for what is no number', () => {
    expect(phone('preko centrale', 'BA', 'bs-BA')).toEqual({
        text: 'preko centrale',
        href: null,
    });
    expect(phone('javascript:1', 'BA', 'bs-BA').href).toBeNull();
});
