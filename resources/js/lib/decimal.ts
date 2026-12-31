/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import {
    formatNumber,
    formatsMeta,
    numberLocale,
    type FormatsMeta,
} from '@/i18n/formats';

/** The signs that part thousands and decimals in the format of the person. */
function signs(meta: FormatsMeta): { group: string; decimal: string } {
    const parts = new Intl.NumberFormat(numberLocale(meta.locale), {
        numberingSystem: 'latn',
        // As amounts are shown: Austria writes 1 250,50 but EUR 1.250,50.
        style: 'currency',
        currency: 'EUR',
    }).formatToParts(1234567.8);
    const sign = (type: string, usual: string) =>
        parts.find((part) => part.type === type)?.value ?? usual;

    return { group: sign('group', ','), decimal: sign('decimal', '.') };
}

/**
 * A number as a person types it, as the plain number the server reads: "1.250,50" and
 * "1250,5" (bs) are "1250.50" and "1250.5". "1.250" is what it is in the format of the
 * person: 1250 in Bosnian, 1.25 in English. What is no number stays as typed, so that
 * the server names the mistake.
 */
export function readDecimal(
    text: string,
    meta: FormatsMeta = formatsMeta(),
): string {
    const { group, decimal } = signs(meta);
    // Arabic and Persian digits and signs, and the long minus, as the app itself shows them.
    const typed = text
        .trim()
        .replace(/[٠-٩۰-۹]/g, (digit) => String(digit.charCodeAt(0) & 15))
        .replace(/٬/g, group)
        .replace(/٫/g, decimal)
        .replace(/^\u2212/, '-');
    const grouped =
        /^(-?[1-9]\d{0,2})((?:([.,\s'’])\d{3})(?:\3\d{3})*)(?:([.,])(\d+))?$/.exec(
            typed,
        );

    if (
        grouped &&
        (grouped[3] === group || /[\s'’]/.test(grouped[3]!)) &&
        (grouped[4] ?? decimal) === decimal
    ) {
        const whole = grouped[1] + grouped[2]!.replace(/\D/g, '');

        return grouped[5] ? `${whole}.${grouped[5]}` : whole;
    }

    // Three decimals stay, so that the server refuses them for an amount: "1,250" (bs) may be meant as 1250.
    return /^-?\d+[.,]\d+$/.test(typed) ? typed.replace(',', '.') : typed;
}

/** A plain number as a person would type it: "1250.5000" is "1250,50" (bs). */
export function showDecimal(
    value: string,
    meta: FormatsMeta = formatsMeta(),
): string {
    const match = /^(-?\d+)\.(\d+)$/.exec(value);

    if (!match) {
        return value;
    }

    const places = match[2]!
        .replace(/0+$/, '')
        .padEnd(Math.min(2, match[2]!.length), '0');

    return `${match[1]}${signs(meta).decimal}${places}`;
}

/**
 * A plain amount as people read it: "1500" is "1.500,00" (bs). Digits after the second stay, so that a refused
 * "1.500" is not shown as another number.
 */
export function showAmount(
    value: string,
    meta: FormatsMeta = formatsMeta(),
): string {
    const match = /^-?\d+(?:\.(\d+))?$/.exec(value);

    return match
        ? formatNumber(
              Number(value),
              Math.max(2, (match[1] ?? '').length),
              meta,
          )
        : value;
}

/** A stored number to read, without the zeros nobody typed: "1250.5000" is "1.250,50" (bs). */
export function formatDecimal(
    value: string,
    least = 0,
    meta: FormatsMeta = formatsMeta(),
): string {
    // A supplier's document may leave a number out.
    if (!/^-?\d+(\.\d+)?$/.test(value)) {
        return value;
    }

    const places = (value.split('.')[1] ?? '').replace(/0+$/, '').length;

    return formatNumber(Number(value), Math.max(least, places), meta);
}
