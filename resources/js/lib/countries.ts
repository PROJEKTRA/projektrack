/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

/**
 * ISO 3166-1 alpha-2 codes plus XK (Kosovo, user-assigned and used by the EU).
 * Same list as App\I18n\Countries (checked by countries.test.ts).
 */
// prettier-ignore
export const COUNTRY_CODES: readonly string[] = [
    'AD', 'AE', 'AF', 'AG', 'AI', 'AL', 'AM', 'AO', 'AQ', 'AR', 'AS', 'AT', 'AU', 'AW', 'AX', 'AZ',
    'BA', 'BB', 'BD', 'BE', 'BF', 'BG', 'BH', 'BI', 'BJ', 'BL', 'BM', 'BN', 'BO', 'BQ', 'BR', 'BS', 'BT', 'BV', 'BW', 'BY', 'BZ',
    'CA', 'CC', 'CD', 'CF', 'CG', 'CH', 'CI', 'CK', 'CL', 'CM', 'CN', 'CO', 'CR', 'CU', 'CV', 'CW', 'CX', 'CY', 'CZ',
    'DE', 'DJ', 'DK', 'DM', 'DO', 'DZ',
    'EC', 'EE', 'EG', 'EH', 'ER', 'ES', 'ET',
    'FI', 'FJ', 'FK', 'FM', 'FO', 'FR',
    'GA', 'GB', 'GD', 'GE', 'GF', 'GG', 'GH', 'GI', 'GL', 'GM', 'GN', 'GP', 'GQ', 'GR', 'GS', 'GT', 'GU', 'GW', 'GY',
    'HK', 'HM', 'HN', 'HR', 'HT', 'HU',
    'ID', 'IE', 'IL', 'IM', 'IN', 'IO', 'IQ', 'IR', 'IS', 'IT',
    'JE', 'JM', 'JO', 'JP',
    'KE', 'KG', 'KH', 'KI', 'KM', 'KN', 'KP', 'KR', 'KW', 'KY', 'KZ',
    'LA', 'LB', 'LC', 'LI', 'LK', 'LR', 'LS', 'LT', 'LU', 'LV', 'LY',
    'MA', 'MC', 'MD', 'ME', 'MF', 'MG', 'MH', 'MK', 'ML', 'MM', 'MN', 'MO', 'MP', 'MQ', 'MR', 'MS', 'MT', 'MU', 'MV', 'MW', 'MX', 'MY', 'MZ',
    'NA', 'NC', 'NE', 'NF', 'NG', 'NI', 'NL', 'NO', 'NP', 'NR', 'NU', 'NZ',
    'OM',
    'PA', 'PE', 'PF', 'PG', 'PH', 'PK', 'PL', 'PM', 'PN', 'PR', 'PS', 'PT', 'PW', 'PY',
    'QA',
    'RE', 'RO', 'RS', 'RU', 'RW',
    'SA', 'SB', 'SC', 'SD', 'SE', 'SG', 'SH', 'SI', 'SJ', 'SK', 'SL', 'SM', 'SN', 'SO', 'SR', 'SS', 'ST', 'SV', 'SX', 'SY', 'SZ',
    'TC', 'TD', 'TF', 'TG', 'TH', 'TJ', 'TK', 'TL', 'TM', 'TN', 'TO', 'TR', 'TT', 'TV', 'TW', 'TZ',
    'UA', 'UG', 'UM', 'US', 'UY', 'UZ',
    'VA', 'VC', 'VE', 'VG', 'VI', 'VN', 'VU',
    'WF', 'WS',
    'XK',
    'YE', 'YT',
    'ZA', 'ZM', 'ZW',
];

/** Shown first, in this order: the countries most customers are in. */
export const PREFERRED_COUNTRIES: readonly string[] = [
    'BA',
    'HR',
    'RS',
    'ME',
    'DE',
    'AT',
    'CH',
];

import { ownName } from './names';

export type CountryChoice = { code: string; name: string };

/**
 * Names that replace the browser's: Palestine is a state, not "territories"
 * (product owner, 10.12.2026, QA-68). By language; same as app/I18n/Countries.php.
 */
const NAMES: Record<string, Record<string, string>> = {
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

/** Name of a country in the locale, from the browser; the code when it has none. */
export function countryName(code: string, locale: string): string {
    const own = NAMES[code];
    if (own !== undefined) {
        return own[locale.split(/[-_]/)[0].toLowerCase()] ?? own.en;
    }
    const table = ownName('region', code, locale);
    if (table !== null) {
        return table;
    }
    try {
        return (
            new Intl.DisplayNames([locale], { type: 'region' }).of(code) ?? code
        );
    } catch {
        return code;
    }
}

function comparer(locale: string): (a: string, b: string) => number {
    try {
        return new Intl.Collator([locale]).compare;
    } catch {
        return new Intl.Collator().compare;
    }
}

/**
 * Every country: the preferred ones first, the others by name in the locale.
 * A kept code that is not in the list (older data) comes last, so it is not lost.
 */
export function countryChoices(
    locale: string,
    kept: readonly (string | null | undefined)[] = [],
): CountryChoice[] {
    const named = (code: string): CountryChoice => ({
        code,
        name: countryName(code, locale),
    });
    const compare = comparer(locale);
    const rest = COUNTRY_CODES.filter((c) => !PREFERRED_COUNTRIES.includes(c));
    const sorted = rest.map(named).sort((a, b) => compare(a.name, b.name));
    const extra = kept.filter(
        (code): code is string => !!code && !COUNTRY_CODES.includes(code),
    );

    return [
        ...PREFERRED_COUNTRIES.map(named),
        ...sorted,
        ...[...new Set(extra)].map(named),
    ];
}
