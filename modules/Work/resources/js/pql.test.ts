/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { describe, expect, it } from 'vitest';
import { quote, suggest } from './pql';

const words = [
    {
        key: 'status',
        name: 'Status',
        kind: 'choice',
        values: ['Otvoreno', 'U toku'],
    },
    { key: 'due', name: 'Rok', kind: 'date', values: [] },
    {
        key: 'assignee',
        name: 'Izvršilac',
        kind: 'person',
        values: ['Ana Marić'],
    },
];
const at = (text: string) =>
    suggest(text, text.length, words).offers.map((o) => o.insert);

describe('suggest', () => {
    it('knows what comes next', () => {
        expect(at('')).toContain('Status');
        expect(at('ro')).toEqual(['Rok']);
        expect(at('due')).toEqual(['Rok']);
        expect(at('status ')).toContain('WAS');
        expect(at('Rok ')).toContain('<=');
        expect(at('status = u')).toEqual(['"U toku"']);
        expect(at('Izvršilac IN (')).toEqual(['currentUser()', '"Ana Marić"']);
        expect(at('status IN (Otvoreno, "U')).toContain('"U toku"');
        expect(at('status IS ')).toEqual(['EMPTY', 'NOT EMPTY']);
        expect(at('status = "U toku" ')).toContain('AND');
        expect(at('status = "U toku" AND ')).toContain('Rok');
        expect(at('ORDER BY ')).toEqual(['Rok']);
        expect(at('ORDER BY due ')).toContain('DESC');
    });

    it('replaces only the word at the caret', () => {
        expect(suggest('sta AND x', 3, words)).toMatchObject({
            from: 0,
            to: 3,
        });
        expect(suggest('status = Ot', 11, words)).toMatchObject({
            from: 9,
            to: 11,
        });
    });
});

it('quotes what needs it', () => {
    expect(quote('Otvoreno')).toBe('Otvoreno');
    expect(quote('U toku')).toBe('"U toku"');
    expect(quote('order')).toBe('"order"');
});
