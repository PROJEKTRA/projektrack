/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { describe, expect, it } from 'vitest';
import { formatDecimal, readDecimal, showDecimal } from './decimal';

const meta = (locale: string) => ({
    locale,
    timeZone: 'UTC',
    datePattern: null,
});

describe('a number as a person types it', () => {
    it.each([
        // Bosnian and German: the point parts thousands, the comma decimals.
        ['bs-BA', '1.250', '1250'],
        ['bs-BA', '1.250,50', '1250.50'],
        ['bs-BA', '12.345.678,9', '12345678.9'],
        ['bs-BA', '-1.250,50', '-1250.50'],
        ['de-DE', '1.250', '1250'],
        ['bs-BA', '1250,50', '1250.50'],
        ['bs-BA', '1,250', '1.25'],
        ['bs-BA', ' 100,5 ', '100.5'],
        // A point that parts no thousands can only be meant as decimals.
        ['bs-BA', '1250.50', '1250.50'],
        ['bs-BA', '1.25', '1.25'],
        ['bs-BA', '0.125', '0.125'],
        ['bs-BA', '1250.5000', '1250.50'],
        // English: the other way round.
        ['en-US', '1,250', '1250'],
        ['en-GB', '1,250.50', '1250.50'],
        ['en-GB', '1.250', '1.25'],
        ['en-GB', '1.125', '1.125'],
        ['en-GB', '1,25', '1.25'],
        // Spaces and the Swiss apostrophe part thousands everywhere.
        ['fr-FR', '1\u202f250,50', '1250.50'],
        ['fr-FR', '1 250', '1250'],
        ['bs-BA', '1 250,50', '1250.50'],
        ['de-CH', '1’250.50', '1250.50'],
        ['de-CH', "1'250", '1250'],
        ['es-ES', '1.250', '1250'],
        // Austria parts a plain number with a space and an amount with a point.
        ['de-AT', '1.250', '1250'],
        ['de-AT', '1.250,50', '1250.50'],
        ['de-AT', '1 250,50', '1250.50'],
        ['ar-SA', '١٬٢٥٠٫٥٠', '1250.50'],
        ['fa-IR', '۱٬۲۵۰٫۵', '1250.5'],
        ['bs-BA', '\u22121.250,50', '-1250.50'],
        ['ar-SA', '١٢٥٠', '1250'],
        ['bs-BA', '\u2212500', '-500'],
        ['bs-BA', '7', '7'],
        ['bs-BA', '', ''],
    ])('reads %s "%s" as "%s"', (locale, typed, plain) => {
        expect(readDecimal(typed, meta(locale))).toBe(plain);
    });

    it.each([
        // Written for another language, or no number: left for the server to refuse.
        ['bs-BA', '1,250.50'],
        ['en-GB', '1.250,50'],
        ['bs-BA', '1.25.50'],
        ['bs-BA', '1.2500,50'],
        ['bs-BA', '0.125.000'],
        ['bs-BA', 'abc'],
        ['bs-BA', '1:30'],
    ])('leaves %s "%s" as it is', (locale, typed) => {
        expect(readDecimal(typed, meta(locale))).toBe(typed);
    });

    it.each([
        ['bs-BA', '1250.5000', '1250,50'],
        ['bs-BA', '80.0000', '80,00'],
        ['bs-BA', '0.1250', '0,125'],
        ['bs-BA', '1.5', '1,5'],
        ['bs-BA', '1', '1'],
        ['bs-BA', '1250', '1250'],
        ['bs-BA', '-30.00', '-30,00'],
        ['bs-BA', '', ''],
        ['bs-BA', 'abc', 'abc'],
        ['en-GB', '1250.5000', '1250.50'],
    ])('shows %s "%s" as "%s"', (locale, plain, shown) => {
        expect(showDecimal(plain, meta(locale))).toBe(shown);
        // What the field shows is read back as the same number.
        expect(Number(readDecimal(shown, meta(locale)))).toEqual(Number(plain));
    });

    it('writes a stored number for reading, with thousands', () => {
        expect(formatDecimal('80.0000', 2, meta('bs-BA'))).toBe('80,00');
        expect(formatDecimal('1250.1250', 2, meta('bs-BA'))).toBe('1.250,125');
        expect(formatDecimal('3.0000', 0, meta('en-GB'))).toBe('3');
        expect(formatDecimal('1.9558300000', 0, meta('bs-BA'))).toBe('1,95583');
        expect(formatDecimal('', 2, meta('bs-BA'))).toBe('');
    });
});
