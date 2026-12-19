/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

/**
 * Names of countries, currencies and languages for the languages of the
 * product, written by scripts/i18n/build-names.ts (BL-139). A browser may
 * lack the names of a language and then answers in its own language without
 * saying so, so these names come first and the browser only for a language
 * the tables do not hold.
 */
type NameTable = {
    region: Record<string, string>;
    currency: Record<string, string>;
    language: Record<string, string>;
};

const TABLES = import.meta.glob<NameTable>('./names/*.json', {
    eager: true,
    import: 'default',
});

const BY_LANGUAGE: Record<string, NameTable> = {};
for (const [path, table] of Object.entries(TABLES)) {
    const language = /\/([a-z]+)\.json$/.exec(path)?.[1];
    if (language !== undefined) {
        BY_LANGUAGE[language] = table;
    }
}

/** The languages of the product that have their own names. */
export const NAME_LOCALES: readonly string[] = Object.keys(BY_LANGUAGE).sort();

export type NameType = keyof NameTable;

/** The name of a code in the language of the locale, null when the tables hold none. */
export function ownName(
    type: NameType,
    code: string,
    locale: string,
): string | null {
    const language = locale.split(/[-_]/)[0].toLowerCase();

    return BY_LANGUAGE[language]?.[type][code] ?? null;
}

/** Name of a language in the language of the locale ("en" in "bs" is "engleski"). */
export function languageName(code: string, locale: string): string {
    const own = ownName('language', code, locale);
    if (own !== null) {
        return own;
    }
    try {
        return (
            new Intl.DisplayNames([locale], { type: 'language' }).of(code) ??
            code
        );
    } catch {
        return code;
    }
}
