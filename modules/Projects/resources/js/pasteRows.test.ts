/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { describe, expect, it } from 'vitest';
import {
    defaultMapping,
    mappingProblem,
    parseTable,
    previewRows,
    requestRows,
} from './pasteRows';

describe('reading pasted spreadsheet rows', () => {
    it('splits a spreadsheet copy at the tabs', () => {
        expect(parseTable('Design\t1:30\t1\nBuild\t2\t')).toEqual([
            ['Design', '1:30', '1'],
            ['Build', '2', ''],
        ]);
    });

    it('splits at semicolons when there is no tab', () => {
        expect(parseTable('Design;1,5\nBuild;2')).toEqual([
            ['Design', '1,5'],
            ['Build', '2'],
        ]);
        expect(parseTable('Design; review\t2')).toEqual([
            ['Design; review', '2'],
        ]);
    });

    it('keeps a single column as one cell per line', () => {
        expect(parseTable('Design\nBuild')).toEqual([['Design'], ['Build']]);
    });

    it('reads quotes: separators, line breaks and doubled quotes inside', () => {
        expect(parseTable('"Plan; ""phase"" one"\t2\n"Two\nlines"\t3')).toEqual(
            [
                ['Plan; "phase" one', '2'],
                ['Two\nlines', '3'],
            ],
        );
        // A quote in the middle of a cell is only a quote.
        expect(parseTable('5" pipe\t1')).toEqual([['5" pipe', '1']]);
    });

    it('leaves out empty lines, takes Windows line ends and pads short rows', () => {
        expect(parseTable('\r\nA\tx\r\n\r\n   \t\nB\r\n')).toEqual([
            ['A', 'x'],
            ['B', ''],
        ]);
        expect(parseTable('')).toEqual([]);
        expect(parseTable(' \n\t\n')).toEqual([]);
    });

    it('does not lose the last row without a line end or an unclosed quote', () => {
        expect(parseTable('A\tb\nC\td')).toEqual([
            ['A', 'b'],
            ['C', 'd'],
        ]);
        expect(parseTable('A\t"open')).toEqual([['A', 'open']]);
    });
});

describe('the column mapping', () => {
    it('proposes name, planned hours and parent code, and skips the rest', () => {
        expect(defaultMapping(5)).toEqual([
            'name',
            'hours',
            'parent',
            'skip',
            'skip',
        ]);
        expect(defaultMapping(1)).toEqual(['name']);
    });

    it('needs a name column and each kind of column once', () => {
        expect(mappingProblem(['skip', 'hours'])).toBe('name');
        expect(mappingProblem(['name', 'name'])).toBe('twice');
        expect(mappingProblem(['hours', 'name', 'skip', 'skip'])).toBeNull();
    });
});

describe('the preview of the rows', () => {
    const codes = ['1', '1.1', '2'];
    const rows = (text: string, header = false, mapping = defaultMapping(3)) =>
        previewRows(parseTable(text), mapping, header, codes);

    it('turns planned hours into whole minutes, never a fraction', () => {
        const [a, b, c, d] = rows('A\t1:30\nB\t1,5\nC\t2\nD\t0,01');

        expect([a.minutes, b.minutes, c.minutes, d.minutes]).toEqual([
            90, 90, 120, 1,
        ]);
        expect(rows('A\t\t').map((r) => r.minutes)).toEqual([null]);
    });

    it('marks what is wrong with a row and why', () => {
        const result = rows(
            [
                'Fine\t1\t1',
                '\t1\t',
                `${'x'.repeat(192)}\t1\t`,
                'Hours\t1:75\t',
                'Hours\tabc\t',
                'Parent\t1\t7',
                'Top\t\t',
            ].join('\n'),
        );

        expect(result.map((r) => r.error)).toEqual([
            null,
            'name',
            'name_long',
            'hours',
            'hours',
            'parent',
            null,
        ]);
    });

    it('skips a header row and numbers the rows as pasted', () => {
        const result = rows('Name\tHours\tParent\nA\t1\t\nB\t2\t', true);

        expect(result.map((r) => [r.line, r.name])).toEqual([
            [2, 'A'],
            [3, 'B'],
        ]);
    });

    it('reads the columns the way they are mapped', () => {
        const result = previewRows(
            parseTable('2\t1.1\tSub\nx\t\tTop'),
            ['hours', 'parent', 'name'],
            false,
            codes,
        );

        expect(result).toEqual([
            { line: 1, name: 'Sub', minutes: 120, parent: '1.1', error: null },
            {
                line: 2,
                name: 'Top',
                minutes: null,
                parent: null,
                error: 'hours',
            },
        ]);
    });

    it('collapses white space in a name and takes it as the server does', () => {
        const [row] = rows('"Two\n  lines"\t1');

        expect(row.name).toBe('Two lines');
        expect(requestRows([row])).toEqual([
            { name: 'Two lines', planned_minutes: 60, parent_code: null },
        ]);
    });
});
