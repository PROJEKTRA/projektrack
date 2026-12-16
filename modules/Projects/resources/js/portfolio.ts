/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
export type SortDirection = 'asc' | 'desc';

/** The direction after a column is chosen (BL-053): the sorted column flips, any other starts ascending. */
export function nextDirection(
    sort: string,
    dir: SortDirection,
    column: string,
): SortDirection {
    return sort === column && dir === 'asc' ? 'desc' : 'asc';
}
