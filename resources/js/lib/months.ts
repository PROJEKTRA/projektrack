/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { formatMonth } from '@/i18n/formats';
import { t } from '@/i18n/strings';

/**
 * Months to choose for a list: "this" and "last" move on with the day, so a
 * saved view stays "last month"; then the months of two years by name.
 */
export function monthChoices(
    today: string,
    usual: { text: string; isThisMonth: boolean },
    now = '',
): { value: string; text: string }[] {
    const [year, month] = today.split('-').map(Number);
    const named = Array.from({ length: 24 }, (_, back) => {
        const at = year * 12 + month - 1 - back;

        return `${Math.floor(at / 12)}-${String((at % 12) + 1).padStart(2, '0')}`;
    });

    // One further back, or to come, that is shown now.
    if (/^\d{4}-\d{2}$/.test(now) && !named.includes(now)) {
        named.unshift(now);
    }

    return [
        { value: '', text: usual.text },
        ...(usual.isThisMonth
            ? []
            : [{ value: 'this', text: t('core:list.this_month') }]),
        { value: 'last', text: t('core:list.last_month') },
        ...named.map((value) => ({ value, text: formatMonth(value) })),
    ];
}
