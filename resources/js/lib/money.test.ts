/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { afterEach, describe, expect, it } from 'vitest';
import { formatMoney, setFormats } from '@/i18n/formats';
import { formatMinor, parseMinor } from './money';

describe('minor units of the server (ISO 4217)', () => {
    afterEach(() =>
        setFormats({ locale: 'en-GB', timeZone: 'UTC', datePattern: null }),
    );

    // Browsers show RSD, ALL, IQD and others with fewer decimals than the server stores (FIN-06).
    it('reads and shows amounts with the decimals the server stores', () => {
        setFormats({
            locale: 'en-GB',
            timeZone: 'UTC',
            datePattern: null,
            currencyDigits: { RSD: 2, ALL: 2, IQD: 3, EUR: 2, JPY: 0 },
        });

        for (const currency of ['RSD', 'ALL']) {
            expect(parseMinor('1500', currency)).toBe(150000);
            expect(parseMinor('1500.25', currency)).toBe(150025);
            expect(formatMinor(150000, currency)).toBe('1500.00');
            expect(formatMoney(150000, currency).replace(/\s+/g, ' ')).toBe(
                `${currency} 1,500.00`,
            );
        }

        expect(parseMinor('2.125', 'IQD')).toBe(2125);
        expect(parseMinor('1500', 'JPY')).toBe(1500);
    });

    it('falls back to the browser only for currencies the server did not send', () => {
        setFormats({
            locale: 'en-GB',
            timeZone: 'UTC',
            datePattern: null,
            currencyDigits: { RSD: 2 },
        });

        expect(parseMinor('2.125', 'KWD')).toBe(2125);
    });
});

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
