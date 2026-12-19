/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
// Writes resources/js/lib/names/<locale>.json: the names of countries,
// currencies and languages for the languages of the product (BL-139).
// A browser may lack the names of a language and then answers in its own
// language without saying so, so the names ship with the product.
// Run on a Node with full ICU (the default): node scripts/i18n/build-names.ts
import { mkdirSync, writeFileSync } from 'node:fs';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { COUNTRY_CODES } from '../../resources/js/lib/countries.ts';

const LOCALES = ['bs', 'en', 'de', 'fr', 'es', 'ar', 'fa'];
const CURRENCIES = [
    'BAM',
    'EUR',
    'USD',
    'CHF',
    'GBP',
    'RSD',
    'HRK',
    'PLN',
    'CZK',
    'HUF',
    'SEK',
    'NOK',
    'DKK',
    'TRY',
];
// Palestine is a state, not "territories" (product owner, 10.12.2026, QA-68).
const OWN: Record<string, Record<string, string>> = {
    PS: {
        bs: 'Palestina',
        en: 'Palestine',
        de: 'Palästina',
        fr: 'Palestine',
        es: 'Palestina',
        ar: 'فلسطين',
        fa: 'فلسطین',
    },
};

const out = resolve(
    dirname(fileURLToPath(import.meta.url)),
    '../../resources/js/lib/names',
);
mkdirSync(out, { recursive: true });

for (const locale of LOCALES) {
    const names = (type: 'region' | 'currency' | 'language') =>
        new Intl.DisplayNames([locale], { type, fallback: 'none' });
    const region = names('region');
    const currency = names('currency');
    const language = names('language');

    const table = {
        region: Object.fromEntries(
            COUNTRY_CODES.map((code) => [
                code,
                OWN[code]?.[locale] ?? region.of(code),
            ]),
        ),
        currency: Object.fromEntries(
            CURRENCIES.map((code) => [code, currency.of(code)]),
        ),
        language: Object.fromEntries(
            LOCALES.map((code) => [code, language.of(code)]),
        ),
    };
    for (const [type, entries] of Object.entries(table)) {
        for (const [code, name] of Object.entries(entries)) {
            if (typeof name !== 'string' || name === '') {
                throw new Error(`No ${type} name for ${code} in ${locale}`);
            }
        }
    }
    writeFileSync(
        resolve(out, `${locale}.json`),
        `${JSON.stringify(table, null, 4)}\n`,
    );
}
console.log(`names: ${LOCALES.length} languages written`);
