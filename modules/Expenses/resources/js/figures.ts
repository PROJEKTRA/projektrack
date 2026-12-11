/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { formatNumber, fractionDigits } from '@/i18n/formats';
import type { Rate } from './types';

/** Minor units as a person types them: 3600 EUR as "36.00". */
export function typed(minor: number, currency: string): string {
    const digits = fractionDigits(currency);
    const text = String(minor).padStart(digits + 1, '0');

    return digits === 0
        ? text
        : `${text.slice(0, -digits)}.${text.slice(-digits)}`;
}

/** A stored decimal without the zeros nobody typed, but with at least so many places. */
export function decimal(value: string, least = 0): string {
    const places = (value.replace(/0+$/, '').split('.')[1] ?? '').length;

    return formatNumber(Number(value), Math.max(least, places));
}

/** The rates of a type on a day; the server checks the choice again. */
export function ratesOn(rates: Rate[], type: string, day: string): Rate[] {
    return rates.filter(
        (r) =>
            r.type === type &&
            r.valid_from <= day &&
            (r.valid_to === null || r.valid_to >= day),
    );
}

/** Sums per currency, never across currencies. */
export function sums(
    rows: { amount_minor: number; currency: string }[],
): [string, number][] {
    const result = new Map<string, number>();
    rows.forEach((r) =>
        result.set(r.currency, (result.get(r.currency) ?? 0) + r.amount_minor),
    );

    return [...result.entries()].sort(([a], [b]) => a.localeCompare(b));
}
