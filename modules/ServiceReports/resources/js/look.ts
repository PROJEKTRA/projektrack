/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

/** What a report shows, how it is grouped and ordered, and its language (S-1840). */
export type Look = {
    columns: string[];
    group: string | null;
    order: string;
    locale: string | null;
};

/** A copy of the look a customer has kept, or the usual one. */
export const usualLook = (kept?: Look): Look => ({
    columns: [...(kept?.columns ?? ['user', 'package'])],
    group: kept?.group ?? null,
    order: kept?.order ?? 'date',
    locale: kept?.locale ?? null,
});
