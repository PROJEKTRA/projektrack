/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { formatsLocale } from '@/i18n/formats';
import { t } from '@/i18n/strings';

/** Half days as days: 5 is 2.5 or 2,5. */
export function formatHalves(halves: number): string {
    return new Intl.NumberFormat(formatsLocale(), {
        maximumFractionDigits: 1,
    }).format(halves / 2);
}

/** "2.5 days", with the number in the regional format. */
export function daysText(halves: number): string {
    return t('absences:days', {
        count: halves / 2,
        shown: formatHalves(halves),
    });
}

/** Days as typed (20, 2.5 or 2,5) in half days; null when it is neither. */
export function parseHalves(text: string): number | null {
    const match = /^(\d{1,3})(?:[.,]([05]))?$/.exec(text.trim());

    return match ? Number(match[1]) * 2 + (match[2] === '5' ? 1 : 0) : null;
}
