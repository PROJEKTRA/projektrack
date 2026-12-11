/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { describe, expect, it } from 'vitest';
import { burndown, lanes, statusIn } from './board';
import type { Row } from './types';

const card = (id: string, over: Partial<Row> = {}) =>
    ({
        id,
        column: 'w1.open',
        assignee: null,
        parent_id: null,
        ...over,
    }) as Row;

describe('board', () => {
    it('puts cards in lanes, those of nobody last', () => {
        const ana = { id: 'a', name: 'Ana' };
        const cards = [
            card('1'),
            card('2', { assignee: { id: 'b', name: 'Berin' } }),
            card('3', { assignee: ana }),
        ];

        expect(
            lanes(cards, 'assignee', []).map((l) => [
                l.name,
                l.cards.map((c) => c.id),
            ]),
        ).toEqual([
            ['Ana', ['3']],
            ['Berin', ['2']],
            [null, ['1']],
        ]);
        expect(lanes(cards, 'none', [])).toHaveLength(1);
    });

    it('finds the status of the own workflow in a column', () => {
        const column = {
            name: 'Done',
            statuses: ['w1.done', 'w2.closed'],
            limit: null,
            category: 'done',
        };

        expect(statusIn(card('1'), column)).toBe('done');
        expect(statusIn(card('2', { column: 'w2.open' }), column)).toBe(
            'closed',
        );
        expect(statusIn(card('3', { column: 'w3.open' }), column)).toBeNull();
    });

    it('draws every day of a sprint down to zero', () => {
        const days = burndown(
            [{ day: '2026-12-01', points: 10, count: 4 }],
            '2026-12-01',
            '2026-12-05',
            'points',
            10,
        );

        expect(days).toHaveLength(5);
        expect(days[0]).toEqual({ day: '2026-12-01', left: 10, ideal: 10 });
        expect(days[4]).toEqual({ day: '2026-12-05', left: null, ideal: 0 });
    });
});
