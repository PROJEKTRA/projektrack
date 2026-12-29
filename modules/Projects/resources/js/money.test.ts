/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { expect, it } from 'vitest';
import { minor } from './money';

it.each([
    ['1250', 'BAM', 125000],
    ['1250.5', 'EUR', 125050],
    // No yen has decimals, and a dinar of Kuwait has three.
    ['100000', 'JPY', 100000],
    ['1250.500', 'KWD', 1250500],
    ['', 'BAM', null],
    // Left for the server to refuse.
    ['1.255', 'BAM', '1.255'],
    ['abc', 'BAM', 'abc'],
])('stores a budget of "%s" %s as %s', (typed, currency, stored) => {
    expect(minor(typed, currency)).toBe(stored);
});
