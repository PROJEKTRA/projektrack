/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { formatMoney, formatNumber } from '@/i18n/formats';
import { t } from '@/i18n/strings';
import { formatHours } from '@/lib/hours';

export type ExplainedFigure = {
    key: string;
    name: string;
    formula: string;
    unit: 'minutes' | 'amount' | 'percent' | 'number';
    state: 'known' | 'not_known';
    value: number | null;
    /** What it is made of; sign -1 is taken away. */
    parts: { key: string; name: string; sign: number; value: number | null }[];
    lacks: { what: string; count: number }[];
    packages: { id: string; name: string; value: number }[];
    /** The page of the single entries, for who may see it. */
    entries: string | null;
};

export type MissingThing = {
    what: string;
    count: number;
    packages: { id: string; name: string; count: number }[];
    people: string[];
    /** Who can repair it; empty where nobody can. */
    who: string[];
    may: boolean;
    url: string | null;
};

/** How the figures of a project are made and what is missing in them (S-2045). */
export type Explanation = {
    day: string;
    currency: string;
    figures: ExplainedFigure[];
    missing: MissingThing[];
};

/** These stay as they are: an issued invoice, and an amount in another currency. */
export const BY_HAND = [
    'invoices_left_out',
    'own_expenses_other',
    'expenses_not_counted',
];

export function amountOf(
    value: number | null,
    unit: ExplainedFigure['unit'],
    currency: string,
): string {
    if (value === null) {
        return t('projects:figures.unknown');
    }

    return unit === 'amount'
        ? formatMoney(value, currency)
        : unit === 'minutes'
          ? t('projects:hours', { booked: formatHours(value) })
          : unit === 'percent'
            ? t('projects:portfolio.percent', { percent: formatNumber(value) })
            : formatNumber(value);
}

/** "Entries without a cost: 2"; time without a contract is counted in hours. */
export const missingText = (thing: { what: string; count: number }): string =>
    t(`projects:missing.what.${thing.what}`, {
        count:
            thing.what === 'unpriced_minutes'
                ? t('projects:hours', { booked: formatHours(thing.count) })
                : formatNumber(thing.count),
    });
