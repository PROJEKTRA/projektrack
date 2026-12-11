/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

/**
 * First-level subdivisions of the countries offered as a list. The names are
 * proper nouns (data, not interface text) and are stored as text in the
 * address. Other countries keep a free text field.
 */
export const REGIONS: Readonly<Record<string, readonly string[]>> = {
    // Two letters, as addresses in the United States are written.
    US: [
        'AL',
        'AK',
        'AZ',
        'AR',
        'CA',
        'CO',
        'CT',
        'DE',
        'DC',
        'FL',
        'GA',
        'HI',
        'ID',
        'IL',
        'IN',
        'IA',
        'KS',
        'KY',
        'LA',
        'ME',
        'MD',
        'MA',
        'MI',
        'MN',
        'MS',
        'MO',
        'MT',
        'NE',
        'NV',
        'NH',
        'NJ',
        'NM',
        'NY',
        'NC',
        'ND',
        'OH',
        'OK',
        'OR',
        'PA',
        'PR',
        'RI',
        'SC',
        'SD',
        'TN',
        'TX',
        'UT',
        'VT',
        'VA',
        'WA',
        'WV',
        'WI',
        'WY',
    ],
    BA: [
        'Federacija Bosne i Hercegovine',
        'Republika Srpska',
        'Brčko distrikt',
    ],
    HR: [
        'Grad Zagreb',
        'Bjelovarsko-bilogorska županija',
        'Brodsko-posavska županija',
        'Dubrovačko-neretvanska županija',
        'Istarska županija',
        'Karlovačka županija',
        'Koprivničko-križevačka županija',
        'Krapinsko-zagorska županija',
        'Ličko-senjska županija',
        'Međimurska županija',
        'Osječko-baranjska županija',
        'Požeško-slavonska županija',
        'Primorsko-goranska županija',
        'Sisačko-moslavačka županija',
        'Splitsko-dalmatinska županija',
        'Šibensko-kninska županija',
        'Varaždinska županija',
        'Virovitičko-podravska županija',
        'Vukovarsko-srijemska županija',
        'Zadarska županija',
        'Zagrebačka županija',
    ],
    RS: [
        'Grad Beograd',
        'Borski okrug',
        'Braničevski okrug',
        'Jablanički okrug',
        'Južnobanatski okrug',
        'Južnobački okrug',
        'Kolubarski okrug',
        'Mačvanski okrug',
        'Moravički okrug',
        'Nišavski okrug',
        'Pčinjski okrug',
        'Pirotski okrug',
        'Podunavski okrug',
        'Pomoravski okrug',
        'Rasinski okrug',
        'Raški okrug',
        'Severnobanatski okrug',
        'Severnobački okrug',
        'Srednjebanatski okrug',
        'Sremski okrug',
        'Šumadijski okrug',
        'Toplički okrug',
        'Zaječarski okrug',
        'Zapadnobački okrug',
        'Zlatiborski okrug',
    ],
    DE: [
        'Baden-Württemberg',
        'Bayern',
        'Berlin',
        'Brandenburg',
        'Bremen',
        'Hamburg',
        'Hessen',
        'Mecklenburg-Vorpommern',
        'Niedersachsen',
        'Nordrhein-Westfalen',
        'Rheinland-Pfalz',
        'Saarland',
        'Sachsen',
        'Sachsen-Anhalt',
        'Schleswig-Holstein',
        'Thüringen',
    ],
    AT: [
        'Burgenland',
        'Kärnten',
        'Niederösterreich',
        'Oberösterreich',
        'Salzburg',
        'Steiermark',
        'Tirol',
        'Vorarlberg',
        'Wien',
    ],
    CH: [
        'Aargau',
        'Appenzell Ausserrhoden',
        'Appenzell Innerrhoden',
        'Basel-Landschaft',
        'Basel-Stadt',
        'Bern',
        'Fribourg',
        'Genève',
        'Glarus',
        'Graubünden',
        'Jura',
        'Luzern',
        'Neuchâtel',
        'Nidwalden',
        'Obwalden',
        'Schaffhausen',
        'Schwyz',
        'Solothurn',
        'St. Gallen',
        'Thurgau',
        'Ticino',
        'Uri',
        'Valais',
        'Vaud',
        'Zug',
        'Zürich',
    ],
};

/** The regions of a country, or null when the country has no list (free text). */
export function regionsOf(
    country: string | null | undefined,
): readonly string[] | null {
    if (!country) {
        return null;
    }

    return REGIONS[country] ?? null;
}

/**
 * The regions of a country to choose from, with a stored value that is not in
 * the list added at the end so it is not lost; null for free text.
 */
export function regionChoices(
    country: string | null | undefined,
    current: string | null | undefined,
): string[] | null {
    const list = regionsOf(country);

    if (!list) {
        return null;
    }

    return current && !list.includes(current) ? [...list, current] : [...list];
}
