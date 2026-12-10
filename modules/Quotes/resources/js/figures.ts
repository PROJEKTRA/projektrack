/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { formatNumber } from '@/i18n/formats';

/** "1.0000" as "1", "62.5000" as "62.50": what a person would type. */
export function plain(value: string | null, least = 0): string {
    const [whole, fraction = ''] = (value ?? '').split('.');
    const short = fraction.replace(/0+$/, '').padEnd(least, '0');

    return short && whole ? `${whole}.${short}` : whole;
}

/** The same in the format of the user, with at least so many decimals. */
export function shown(value: string, least = 0): string {
    const text = plain(value, least);

    return formatNumber(Number(text), (text.split('.')[1] ?? '').length);
}

/** Margin of the net in percent, one decimal; nothing for an empty quote. */
export function marginPercent(margin: number, net: number): string {
    return net === 0 ? '' : `${formatNumber((margin / net) * 100, 1)} %`;
}
