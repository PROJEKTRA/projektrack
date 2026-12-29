/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

import { formatMoney, formatPlain, fractionDigits } from '@/i18n/formats';
import { t } from '@/i18n/strings';
import { readDecimal } from '@/lib/decimal';
import { parseHours } from '@/lib/hours';
import { parseMinor } from '@/lib/money';

/** The most `parseHours` and `parseMinor` read: five digits of hours, ten of money. */
const MOST_HOURS = 99_999;
const MOST_MONEY = 9_999_999_999;
/** The most minor units the server keeps for a budget. */
const MOST_MINOR = 1_000_000_000_000;

/** Hours as the person writes them ("1.500" is 1500 in Bosnian), in minutes; null if they cannot be read. */
export const readHours = (text: string): number | null =>
    parseHours(readDecimal(text));

export const hoursUnread = (): string =>
    t('projects:errors.budget_hours', { max: formatPlain(MOST_HOURS) });

export type Budget = { budget_minutes?: string; budget_minor?: string };

/**
 * The budget of a project or contract as the server takes it: whole minutes and
 * minor units. What cannot be read is an error of its field and is never sent, or
 * the server would read it as minutes or minor units (S-1944).
 */
export function readBudget(
    typed: Budget,
    currency: string,
): { values: Partial<Record<keyof Budget, number | null>>; errors: Budget } {
    const values: Partial<Record<keyof Budget, number | null>> = {};
    const errors: Budget = {};

    if (typed.budget_minutes !== undefined) {
        const text = typed.budget_minutes.trim();
        values.budget_minutes = text === '' ? null : readHours(text);

        if (text !== '' && values.budget_minutes === null) {
            errors.budget_minutes = hoursUnread();
        }
    }

    if (typed.budget_minor !== undefined) {
        const text = typed.budget_minor.trim();
        const minor = parseMinor(text, currency);
        values.budget_minor =
            minor !== null && minor > MOST_MINOR ? null : minor;

        if (text !== '' && values.budget_minor === null) {
            errors.budget_minor = t('projects:errors.budget_amount', {
                max: formatMoney(
                    Math.min(
                        (MOST_MONEY + 1) * 10 ** fractionDigits(currency) - 1,
                        MOST_MINOR,
                    ),
                    currency,
                ),
            });
        }
    }

    return { values, errors };
}
