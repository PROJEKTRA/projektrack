/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { readFileSync } from 'node:fs';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { describe, expect, it } from 'vitest';
import { COUNTRY_CODES, countryChoices, countryName } from './countries';

const ROOT = resolve(dirname(fileURLToPath(import.meta.url)), '../../..');

describe('countries', () => {
    it('lists every ISO 3166-1 alpha-2 code and XK once, in order', () => {
        expect(COUNTRY_CODES).toHaveLength(250);
        expect(new Set(COUNTRY_CODES).size).toBe(250);
        expect([...COUNTRY_CODES].sort()).toEqual([...COUNTRY_CODES]);
        expect(COUNTRY_CODES.every((c) => /^[A-Z]{2}$/.test(c))).toBe(true);
        expect(COUNTRY_CODES).toEqual(expect.arrayContaining(['BA', 'XK']));
    });

    it('is the same list the server accepts', () => {
        const php = readFileSync(
            resolve(ROOT, 'app/I18n/Countries.php'),
            'utf8',
        );
        const list = /CODES = \[([^\]]*)\]/.exec(php)?.[1] ?? '';
        const server = [...list.matchAll(/'([A-Z]{2})'/g)].map((m) => m[1]);

        expect(server).toEqual([...COUNTRY_CODES]);
    });

    it('names a country in the locale', () => {
        expect(countryName('DE', 'de')).toBe('Deutschland');
        expect(countryName('DE', 'en')).toBe('Germany');
        expect(countryName('BA', '!!')).toBe('BA');
    });

    it('names Palestine and Kosovo as states in every language (product owner, 10.12.2026)', () => {
        expect(countryName('PS', 'bs')).toBe('Palestina');
        expect(countryName('PS', 'en')).toBe('Palestine');
        expect(countryName('PS', 'de')).toBe('Palästina');
        expect(countryName('PS', 'en-GB')).toBe('Palestine');
        expect(countryName('XK', 'bs')).toBe('Kosovo');
        expect(countryName('XK', 'de')).toBe('Kosovo');
    });

    it('puts the preferred countries first, the others by name', () => {
        const choices = countryChoices('en');
        const first = choices.slice(0, 7).map((c) => c.code);
        const names = choices.slice(7).map((c) => c.name);
        const sorted = [...names].sort((a, b) => a.localeCompare(b, 'en'));

        expect(first).toEqual(['BA', 'HR', 'RS', 'ME', 'DE', 'AT', 'CH']);
        expect(choices).toHaveLength(250);
        expect(names).toEqual(sorted);
    });

    it('keeps a stored code that is not in the list, once, at the end', () => {
        const kept = ['QQ', 'DE', 'QQ', null];
        const codes = countryChoices('en', kept).map((c) => c.code);

        expect(codes).toHaveLength(251);
        expect(codes.at(-1)).toBe('QQ');
        expect(codes.filter((c) => c === 'DE')).toHaveLength(1);
    });
});
