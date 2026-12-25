/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { describe, expect, it } from 'vitest';
import {
    burndown,
    DEFAULT_VIEW,
    edge,
    idleDays,
    lanes,
    laneChange,
    late,
    NO_QUICK,
    ownRow,
    quick,
    boardAddress,
    boardAsked,
    readView,
    statusIn,
} from './board';
import type { Quick } from './board';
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

describe('board display (BL-097, BL-090)', () => {
    const today = '2026-12-14';

    it('puts cards in lanes by priority in its order, and by the first label', () => {
        const cards = [
            card('1', { priority: 'low', labels: [] }),
            card('2', { priority: 'highest', labels: ['web', 'api'] }),
        ];
        const priorities = [
            { id: 'highest', name: 'Highest' },
            { id: 'normal', name: 'Normal' },
            { id: 'low', name: 'Low' },
        ];

        expect(lanes(cards, 'priority', priorities).map((l) => l.name)).toEqual(
            ['Highest', 'Low'],
        );
        expect(
            lanes(cards, 'label', []).map((l) => [
                l.name,
                l.cards.map((c) => c.id),
            ]),
        ).toEqual([
            ['web', ['2']],
            [null, ['1']],
        ]);
    });

    it('finds cards by words, key, person and priority', () => {
        const cards = [
            card('1', {
                key: 'PRO-1',
                title: 'Čarobni portal',
                priority: 'high',
                assignee: { id: 'a', name: 'Ana' },
            }),
            card('2', { key: 'PRO-2', title: 'Server', priority: 'low' }),
        ];
        const ids = (q: Partial<Quick>) =>
            quick(cards, { ...NO_QUICK, ...q }).map((c) => c.id);

        expect(ids({})).toEqual(['1', '2']);
        expect(ids({ text: 'PORTAL ' })).toEqual(['1']);
        expect(ids({ text: 'pro-2' })).toEqual(['2']);
        expect(ids({ assignee: 'a' })).toEqual(['1']);
        expect(ids({ assignee: 'none' })).toEqual(['2']);
        expect(ids({ priority: 'low' })).toEqual(['2']);
    });

    it('tells how long open work stands still and what is late', () => {
        const open = card('1', {
            category: 'todo',
            updated_at: '2026-12-01T10:00:00+00:00',
            due_date: '2026-12-13',
        });

        expect(idleDays(open, today)).toBe(13);
        expect(late(open, today)).toBe(true);
        expect(idleDays({ ...open, category: 'done' }, today)).toBe(0);
        expect(late({ ...open, category: 'done' }, today)).toBe(false);
        expect(edge(open, 'none', today)).toBe('');
        expect(edge(open, 'due', today)).toContain('border-s-destructive');
        expect(
            edge({ ...open, priority: 'highest' }, 'priority', today),
        ).toContain('border-s-destructive');
    });

    it('goes into an address and comes back as it was (S-1808)', () => {
        const view = {
            ...DEFAULT_VIEW,
            fields: [],
            wide: true,
            lanes: 'priority' as const,
        };
        const quick = { text: 'pay', assignee: '', priority: 'high' };
        const back = boardAsked(boardAddress(view, quick));
        expect(readView(back.view)).toEqual(view);
        expect(back.quick).toEqual(quick);
        expect(boardAddress(view, quick)).not.toHaveProperty('assignee');
    });

    it('keeps what a person chose and survives what is not one', () => {
        expect(readView(null)).toEqual(DEFAULT_VIEW);
        expect(readView('{broken')).toEqual(DEFAULT_VIEW);
        expect(
            readView(
                JSON.stringify({
                    compact: true,
                    lanes: 'label',
                    colour: 'pink',
                    fields: ['due', 'nonsense'],
                }),
            ),
        ).toEqual({
            ...DEFAULT_VIEW,
            compact: true,
            lanes: 'label',
            fields: ['due'],
        });
    });
});

describe('the edge coloured by label', () => {
    const card = (labels: string[]) => ({ labels }) as unknown as Row;

    it('gives a label the same colour on every card and leaves a card without one plain', () => {
        const colour = edge(card(['urgent']), 'label', '2026-12-14');

        expect(colour).toMatch(/^border-s-4 border-s-chart-[1-5]$/);
        // The order in which the labels were typed does not matter.
        expect(edge(card(['web', 'urgent']), 'label', '2026-12-14')).toBe(
            edge(card(['urgent', 'web']), 'label', '2026-12-14'),
        );
        expect(edge(card([]), 'label', '2026-12-14')).toBe('');
        expect(
            new Set(
                ['a', 'b', 'c', 'd', 'e'].map((l) =>
                    edge(card([l]), 'label', '2026-12-14'),
                ),
            ).size,
        ).toBe(5);
    });
});

describe('findings of the review', () => {
    it('keeps the columns when rows are on and no card matches', () => {
        expect(lanes([], 'assignee', [])).toEqual([
            { id: '', name: null, cards: [] },
        ]);
        expect(
            lanes([], 'priority', [{ id: 'high', name: 'High' }]),
        ).toHaveLength(1);
    });

    it('lets a card go to a column of its own row only', () => {
        const rows = [
            { id: 'a-b', name: 'A', cards: [card('1')] },
            { id: '', name: null, cards: [card('2')] },
        ];

        expect(ownRow(rows, '1', 'a-b-2')).toBe(true);
        expect(ownRow(rows, '1', '-2')).toBe(false);
        expect(ownRow(rows, '2', '-0')).toBe(true);
        expect(ownRow(rows, undefined, '-0')).toBe(false);
        expect(ownRow(rows, '2', null)).toBe(false);
    });

    it('sets the field of the row a card is dropped into', () => {
        const ana = card('1', {
            assignee: { id: 'a', name: 'Ana' },
            parent_id: 'p1',
            priority: 'high',
        });

        expect(laneChange(ana, 'assignee', 'b')).toEqual({ assignee_id: 'b' });
        expect(laneChange(ana, 'assignee', '')).toEqual({ assignee_id: null });
        expect(laneChange(ana, 'assignee', 'a')).toBeNull();
        expect(laneChange(ana, 'parent', 'p2')).toEqual({ parent_id: 'p2' });
        expect(laneChange(ana, 'priority', 'low')).toEqual({ priority: 'low' });
        expect(laneChange(ana, 'priority', '')).toBeNull();
        expect(laneChange(ana, 'priority', 'high')).toBeNull();
        expect(laneChange(ana, 'label', 'x')).toBeNull();
        expect(laneChange(ana, 'none', '')).toBeNull();
        expect(laneChange(card('2'), 'assignee', '')).toBeNull();
    });

    it('counts the days in the time zone, not in UTC', () => {
        const late = card('1', {
            category: 'todo',
            updated_at: '2026-12-01T23:30:00+00:00',
        });

        expect(idleDays(late, '2026-12-09', 'UTC')).toBe(8);
        expect(idleDays(late, '2026-12-09', 'Europe/Sarajevo')).toBe(7);
    });
});
