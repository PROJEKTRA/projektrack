/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

import { ownName } from './names';

/** Currencies a user picks from. Same list as App\Domain\Money\Currencies. */
export const OFFERED_CURRENCIES: readonly string[] = ['BAM', 'EUR', 'USD'];

export type CurrencyChoice = { code: string; name: string };

/** Name of a currency in the locale, from the browser; the code when it has none. */
export function currencyName(code: string, locale: string): string {
    const table = ownName('currency', code, locale);
    if (table !== null) {
        return table;
    }
    try {
        return (
            new Intl.DisplayNames([locale], { type: 'currency' }).of(code) ??
            code
        );
    } catch {
        return code;
    }
}

/**
 * The offered currencies, then any other ISO code kept (a stored value of an
 * older record, the base currency), so an existing value stays selectable.
 */
export function currencyChoices(
    locale: string,
    kept: readonly (string | null | undefined)[] = [],
): CurrencyChoice[] {
    const codes = [...OFFERED_CURRENCIES];

    for (const code of kept) {
        if (code && /^[A-Z]{3}$/.test(code) && !codes.includes(code)) {
            codes.push(code);
        }
    }

    return codes.map((code) => ({ code, name: currencyName(code, locale) }));
}
