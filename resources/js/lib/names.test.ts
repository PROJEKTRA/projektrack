/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { afterEach, describe, expect, it, vi } from 'vitest';
import { COUNTRY_CODES, countryName } from './countries';
import { currencyName } from './currencies';
import { languageName, NAME_LOCALES } from './names';

/**
 * A browser without the names of a language answers in its own language
 * (here German) and does not say so: the names must not come from there for
 * the languages of the product (BL-139).
 */
function browserWithoutNames(): void {
    vi.stubGlobal('Intl', {
        ...Intl,
        DisplayNames: class {
            of(code: string): string {
                return `de:${code}`;
            }
        },
    });
}

afterEach(() => vi.unstubAllGlobals());

describe('names of countries, currencies and languages', () => {
    it('are the ones of the language, not the ones of the browser', () => {
        browserWithoutNames();

        expect(countryName('DE', 'bs')).toBe('Njemačka');
        expect(countryName('BA', 'bs')).toBe('Bosna i Hercegovina');
        expect(currencyName('EUR', 'bs')).toBe('Euro');
        expect(currencyName('BAM', 'bs')).toBe(
            'Bosanskohercegovačka konvertibilna marka',
        );
        expect(languageName('en', 'bs')).toBe('engleski');
        expect(languageName('de', 'bs')).toBe('njemački');
        expect(languageName('bs', 'bs')).toBe('bosanski');
    });

    it('follow a regional variant of the language', () => {
        browserWithoutNames();

        expect(countryName('DE', 'bs-BA')).toBe('Njemačka');
        expect(languageName('en', 'de-AT')).toBe('Englisch');
    });

    it('exist for every country of every language of the product', () => {
        browserWithoutNames();

        for (const locale of NAME_LOCALES) {
            for (const code of COUNTRY_CODES) {
                const name = countryName(code, locale);

                expect(name, `${locale} ${code}`).not.toBe(code);
                expect(name, `${locale} ${code}`).not.toMatch(/^de:/);
            }
        }
    });

    it('keep the own name of Palestine', () => {
        browserWithoutNames();

        expect(countryName('PS', 'bs')).toBe('Palestina');
    });

    it('fall back to the browser for a language of the product the tables do not hold', () => {
        browserWithoutNames();

        expect(countryName('DE', 'tr')).toBe('de:DE');
    });
});
