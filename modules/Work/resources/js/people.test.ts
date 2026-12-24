// Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
// SPDX-License-Identifier: AGPL-3.0-only
import { describe, expect, it, vi } from 'vitest';
import { choiceName, naming } from './people';

vi.mock('@/i18n/strings', () => ({
    t: (key: string, values: Record<string, string>) =>
        `${key} ${values.name} ${values.date}`,
}));
vi.mock('@/i18n/formats', () => ({ formatDay: (day: string) => `[${day}]` }));

describe('naming', () => {
    it('leaves out who would hear of nothing', () => {
        const people = [
            { id: '1', name: 'Ana Demo', told: true },
            { id: '2', name: 'Ana View', told: false },
        ];

        expect(naming('@ana', 4, people).offers.map((p) => p.id)).toEqual([
            '1',
        ]);
    });
});

describe('choiceName', () => {
    it('adds until when somebody is away, and leaves the others as they are', () => {
        expect(choiceName({ id: '1', name: 'Demo' })).toBe('Demo');
        expect(choiceName({ id: '1', name: 'Demo', away: null })).toBe('Demo');
        expect(choiceName({ id: '1', name: 'Demo', away: '2026-11-09' })).toBe(
            'work:away_until Demo [2026-11-09]',
        );
    });
});

describe('naming somebody after "@" (S-1755)', () => {
    const people = [
        { id: '1', name: 'Amira Hodžić' },
        { id: '2', name: 'Amir Kovač' },
        { id: '3', name: 'Đorđe Demo' },
    ];
    const at = (text: string, caret = text.length) =>
        naming(text, caret, people);
    const names = (text: string, caret?: number) =>
        at(text, caret).offers.map((p) => p.name);

    it('offers who fits the letters typed so far, also by surname and without marks', () => {
        expect(names('Hi @ami')).toEqual(['Amira Hodžić', 'Amir Kovač']);
        expect(names('@hodzic')).toEqual(['Amira Hodžić']);
        expect(names('@AMIRA HO')).toEqual(['Amira Hodžić']);
        expect(names('(@djordje')).toEqual([]);
        expect(names('(@dorde')).toEqual(['Đorđe Demo']);
        expect(names('@')).toHaveLength(3);
        // The middle of a word is no beginning of a name.
        expect(names('@mira')).toEqual([]);
    });

    it('looks at the word before the cursor and says what to replace', () => {
        const text = 'Hi @ami, thanks';

        expect(at(text, 7)).toMatchObject({ from: 3, to: 7 });
        expect(names(text, 7)).toHaveLength(2);
        expect(names(text)).toEqual([]);
        expect(names('Hi @ami', 2)).toEqual([]);
    });

    it('stays quiet in an address, on the next line and behind a finished name', () => {
        expect(names('info@ami')).toEqual([]);
        expect(names('@\nami')).toEqual([]);
        expect(names('@Amira Hodžić ')).toEqual([]);
        expect(names('@Amira Hodžić please')).toEqual([]);
        expect(names('no sign')).toEqual([]);
    });

    it('offers eight people at most', () => {
        const many = Array.from({ length: 20 }, (_, i) => ({
            id: `${i}`,
            name: `Demo ${i}`,
        }));

        expect(naming('@demo', 5, many).offers).toHaveLength(8);
    });
});
