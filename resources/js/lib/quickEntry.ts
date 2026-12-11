/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

import { parseHours } from '@/lib/hours';

/**
 * "1:30 website" or "1.5h website": minutes to book and the words to look for.
 * A bare whole number counts as hours only with words after it and up to 24,
 * so the number of a task or an invoice is still found.
 */
export function readQuickEntry(text: string): {
    minutes: number | null;
    words: string;
} {
    const value = text.trim();
    const [first = '', ...rest] = value.split(/\s+/);
    const bare = first.replace(/h$/i, '');
    const minutes = parseHours(bare);
    const marked = bare !== first || /[:.,]/.test(first);

    if (
        minutes === null ||
        minutes === 0 ||
        minutes > 24 * 60 ||
        (!marked && rest.length === 0)
    ) {
        return { minutes: null, words: value };
    }

    return { minutes, words: rest.join(' ') };
}
