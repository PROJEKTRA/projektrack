/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { fractionDigits } from '@/i18n/formats';

/**
 * "1234.50" or "1234,5" as whole minor units of the currency (123450 for
 * EUR); null for anything else. Digits are read as text, never through a
 * float, and nothing is rounded: more decimals than the currency has is null.
 */
export function parseMinor(text: string, currency: string): number | null {
    const digits = fractionDigits(currency);
    const match = /^(\d{1,10})(?:[.,](\d+))?$/.exec(text.trim());

    if (!match || (match[2] ?? '').length > digits) {
        return null;
    }

    return Number(match[1] + (match[2] ?? '').padEnd(digits, '0'));
}

/** Minor units as the plain amount an input shows: 123450 EUR as "1234.50". */
export function formatMinor(minor: number, currency: string): string {
    const digits = fractionDigits(currency);
    const text = String(Math.abs(minor)).padStart(digits + 1, '0');
    const whole = digits === 0 ? text : text.slice(0, -digits);

    return (
        (minor < 0 ? '-' : '') +
        whole +
        (digits === 0 ? '' : `.${text.slice(-digits)}`)
    );
}
