/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

import { parseHours } from '@/lib/hours';

/** 45 is minutes, 1:30 hours and minutes; null if it is neither. */
export function parseMinutes(text: string): number | null {
    const value = text.trim();

    return /^\d{1,6}$/.test(value) ? Number(value) : parseHours(value);
}
