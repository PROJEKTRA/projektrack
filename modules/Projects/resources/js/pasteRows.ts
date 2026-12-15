/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { parseHours } from '@/lib/hours';

/*
 * Rows copied out of a spreadsheet as work packages (BL-055). Everything here
 * runs in the browser before anything is sent; the server checks again.
 */

/** The most rows one paste takes; the server has the same limit. */
export const MAX_ROWS = 200;

/** What a pasted column holds. */
export type Field = 'name' | 'hours' | 'parent' | 'skip';

export const FIELDS: Field[] = ['name', 'hours', 'parent', 'skip'];

export type RowError = 'name' | 'name_long' | 'hours' | 'parent';

export type PreviewRow = {
    /** The place of the row in the pasted text, from 1. */
    line: number;
    name: string;
    /** Whole minutes of the planned hours, or none. */
    minutes: number | null;
    /** The WBS code of the parent, or none for the top level. */
    parent: string | null;
    error: RowError | null;
};

export type RequestRow = {
    name: string;
    planned_minutes: number | null;
    parent_code: string | null;
};

/**
 * Cells of a pasted text: columns are separated by tabs (a spreadsheet copy)
 * or, without any tab, by semicolons. A cell in quotes may hold the
 * separator, line breaks and "" for a quote. Empty lines are left out; every
 * row has the same number of cells.
 */
export function parseTable(text: string): string[][] {
    const separator = text.includes('\t') ? '\t' : ';';
    const rows: string[][] = [];
    let row: string[] = [];
    let cell = '';
    let quoted = false;
    let atStart = true;

    const endCell = (): void => {
        row.push(cell.trim());
        cell = '';
        atStart = true;
    };
    const endRow = (): void => {
        endCell();

        if (row.some((value) => value !== '')) {
            rows.push(row);
        }

        row = [];
    };

    for (let i = 0; i < text.length; i++) {
        const char = text[i];

        if (quoted) {
            if (char !== '"') {
                cell += char;
            } else if (text[i + 1] === '"') {
                cell += '"';
                i++;
            } else {
                quoted = false;
            }

            continue;
        }

        if (char === '"' && atStart) {
            quoted = true;
            atStart = false;
        } else if (char === separator) {
            endCell();
        } else if (char === '\n' || char === '\r') {
            if (char === '\r' && text[i + 1] === '\n') {
                i++;
            }

            endRow();
        } else {
            cell += char;
            atStart = atStart && (char === ' ' || char === ' ');
        }
    }

    endRow();

    const width = Math.max(0, ...rows.map((r) => r.length));

    return rows.map((r) => [...r, ...Array<string>(width - r.length).fill('')]);
}

/** The first columns are name, planned hours and parent code; the rest is not used. */
export function defaultMapping(columns: number): Field[] {
    return Array.from(
        { length: columns },
        (_, i) => (['name', 'hours', 'parent'] as const)[i] ?? 'skip',
    );
}

/** Why the mapping cannot be used: no name column, or a column kind chosen twice. */
export function mappingProblem(mapping: Field[]): 'name' | 'twice' | null {
    const used = mapping.filter((field) => field !== 'skip');

    if (!used.includes('name')) {
        return 'name';
    }

    return new Set(used).size === used.length ? null : 'twice';
}

function rowError(
    name: string,
    hours: string,
    minutes: number | null,
    parent: string | null,
    codes: ReadonlySet<string>,
): RowError | null {
    if (name === '') {
        return 'name';
    }

    if (name.length > 191) {
        return 'name_long';
    }

    if (hours !== '' && minutes === null) {
        return 'hours';
    }

    return parent !== null && !codes.has(parent) ? 'parent' : null;
}

/**
 * The rows as work packages with what is wrong with each. Planned hours are
 * read as 1:30, 1,5 or 2 and become whole minutes. A parent is the WBS code of
 * a work package that exists in the project.
 */
export function previewRows(
    table: string[][],
    mapping: Field[],
    header: boolean,
    codes: readonly string[],
): PreviewRow[] {
    const known = new Set(codes);
    const at = (field: Field): number => mapping.indexOf(field);

    return table.flatMap((cells, index) => {
        if (header && index === 0) {
            return [];
        }

        const name = (cells[at('name')] ?? '').replace(/\s+/g, ' ');
        const hours = cells[at('hours')] ?? '';
        const minutes = hours === '' ? null : parseHours(hours);
        const code = cells[at('parent')] ?? '';
        const parent = code === '' ? null : code;

        return [
            {
                line: index + 1,
                name,
                minutes,
                parent,
                error: rowError(name, hours, minutes, parent, known),
            },
        ];
    });
}

/** What the server takes for each row. */
export function requestRows(rows: PreviewRow[]): RequestRow[] {
    return rows.map((row) => ({
        name: row.name,
        planned_minutes: row.minutes,
        parent_code: row.parent,
    }));
}
