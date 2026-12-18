/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { describe, expect, it } from 'vitest';
import { hasLongTable, ROWS_SHOWN } from './releaseNotes';

const table = (rows: number) =>
    `<table><thead><tr><th>A</th></tr></thead><tbody>${'<tr><td>x</td></tr>'.repeat(rows)}</tbody></table>`;

describe('release notes', () => {
    it('knows a table that is longer than the rows shown at first', () => {
        expect(hasLongTable(table(ROWS_SHOWN))).toBe(false);
        expect(hasLongTable(table(ROWS_SHOWN + 1))).toBe(true);
        expect(hasLongTable('<p>No table.</p>')).toBe(false);
    });
});
