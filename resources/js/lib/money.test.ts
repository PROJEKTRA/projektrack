/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { describe, expect, it } from 'vitest';
import { formatMinor, parseMinor } from './money';

describe('parseMinor', () => {
    it('reads an amount as whole minor units of the currency', () => {
        expect(parseMinor('1234.50', 'EUR')).toBe(123450);
        expect(parseMinor('1234,5', 'EUR')).toBe(123450);
        expect(parseMinor(' 7 ', 'EUR')).toBe(700);
        expect(parseMinor('0.10', 'BAM')).toBe(10);
        // Currencies without minor units and with three digits.
        expect(parseMinor('1500', 'JPY')).toBe(1500);
        expect(parseMinor('2.125', 'KWD')).toBe(2125);
    });

    it('never rounds or guesses', () => {
        expect(parseMinor('1.005', 'EUR')).toBeNull();
        expect(parseMinor('15.5', 'JPY')).toBeNull();
        expect(parseMinor('-1', 'EUR')).toBeNull();
        expect(parseMinor('1e3', 'EUR')).toBeNull();
        expect(parseMinor('1.000,00', 'EUR')).toBeNull();
        expect(parseMinor('', 'EUR')).toBeNull();
        // Ten digits before the separator at most, as the server takes them.
        expect(parseMinor('12345678901', 'EUR')).toBeNull();
    });
});

describe('formatMinor', () => {
    it('writes minor units back as the amount the field shows', () => {
        expect(formatMinor(123450, 'EUR')).toBe('1234.50');
        expect(formatMinor(5, 'EUR')).toBe('0.05');
        expect(formatMinor(1500, 'JPY')).toBe('1500');
        expect(formatMinor(2125, 'KWD')).toBe('2.125');
    });
});
