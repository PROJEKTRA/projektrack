/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { readFileSync } from 'node:fs';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { describe, expect, it } from 'vitest';
import {
    currencyChoices,
    currencyName,
    OFFERED_CURRENCIES,
} from './currencies';

const ROOT = resolve(dirname(fileURLToPath(import.meta.url)), '../../..');

describe('currencies', () => {
    it('offers BAM, EUR and USD, as the server allows them', () => {
        const php = readFileSync(
            resolve(ROOT, 'app/Domain/Money/Currencies.php'),
            'utf8',
        );
        const offered = /OFFERED = \[([^\]]*)\]/.exec(php)?.[1] ?? '';
        const server = [...offered.matchAll(/'([A-Z]{3})'/g)].map((m) => m[1]);

        expect(OFFERED_CURRENCIES).toEqual(['BAM', 'EUR', 'USD']);
        expect(server).toEqual([...OFFERED_CURRENCIES]);
    });

    it('names a currency in the locale', () => {
        expect(currencyName('EUR', 'en')).toBe('Euro');
        expect(currencyName('EUR', 'de')).toBe('Euro');
        expect(currencyName('USD', 'en')).toBe('US Dollar');
    });

    it('keeps a stored ISO code selectable, once, at the end', () => {
        const kept = ['CHF', 'EUR', 'CHF', null, ''];
        const codes = currencyChoices('en', kept).map((c) => c.code);

        expect(codes).toEqual(['BAM', 'EUR', 'USD', 'CHF']);
    });

    it('ignores a kept value that is no ISO code', () => {
        const kept = ['eur', 'EURO', 'E1'];
        const codes = currencyChoices('en', kept).map((c) => c.code);

        expect(codes).toEqual(['BAM', 'EUR', 'USD']);
    });

    it('falls back to the code when the locale is unusable', () => {
        expect(currencyName('EUR', '!!')).toBe('EUR');
    });
});
