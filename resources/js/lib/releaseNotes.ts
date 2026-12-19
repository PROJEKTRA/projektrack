/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

/** Rows of a table in the release notes that show before "Show all". */
export const ROWS_SHOWN = 8;

/** Whether a table of the rendered notes has more rows than are shown at first. */
export function hasLongTable(html: string, limit = ROWS_SHOWN): boolean {
    const doc = new DOMParser().parseFromString(html, 'text/html');

    return [...doc.querySelectorAll('tbody')].some(
        (body) => body.rows.length > limit,
    );
}
