/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { expect, it, vi } from 'vitest';
import { boxAt, freeKey, layout, waysOut } from './workflow';
import type { Transition } from './workflow';

const way = (key: string, changes: Partial<Transition>): Transition => ({
    key,
    name: key,
    from: [],
    to: 'done',
    who: 'anyone',
    roles: [],
    other: false,
    require: [],
    assign: 'keep',
    tell: [],
    ...changes,
});

it('offers only the ways a role may take', () => {
    const ways = [
        way('a', { from: ['todo'] }),
        way('b', { who: 'lead' }),
        way('c', { who: 'assignee', to: 'doing' }),
        way('d', { to: 'todo' }),
        way('e', { who: 'reporter' }),
        way('f', { who: 'role' }),
    ];
    const keys = (role: string) =>
        waysOut(ways, 'todo', role).map((x) => x.key);

    expect(keys('anyone')).toEqual(['a']);
    expect(keys('assignee')).toEqual(['a', 'c']);
    expect(keys('reporter')).toEqual(['a', 'e']);
    expect(keys('role')).toEqual(['a', 'f']);
    expect(keys('lead')).toEqual(['a', 'b', 'c', 'e', 'f']);
});

it('finds a key nobody uses', () => {
    vi.useFakeTimers({ now: 1_800_000_000_000 });
    const first = freeKey('status', []);
    expect(first).toMatch(/^status_[a-z0-9]{8}$/);
    expect(freeKey('status', [first])).not.toBe(first);
    // Not one that an older version had, although the current one does not know it any more.
    vi.advanceTimersByTime(1000);
    expect(freeKey('status', [])).not.toBe(first);
    vi.useRealTimers();
});

it('draws ways between neighbours and leaves out broken ones', () => {
    const statuses = ['todo', 'done'].map((key) => ({
        key,
        name: key,
        category: 'todo',
    }));
    const drawn = layout(statuses, [
        way('a', { from: ['todo'] }),
        way('b', { from: ['done'], to: 'todo' }),
        way('c', { from: ['gone'] }),
        way('d', {}),
    ]);

    expect(drawn.arcs.map((x) => [x.key, x.forward])).toEqual([
        ['a-todo', true],
        ['b-done', false],
    ]);
    expect(drawn.boxes.map((x) => x.everywhere)).toEqual([false, true]);
});

it('puts a status where it was placed, and a new one beside the others (S-1764)', () => {
    const at = (key: string, place: { x?: number; y?: number }) => ({
        key,
        name: key,
        category: 'todo',
        ...place,
    });
    const ways = [
        way('a', { from: ['one'], to: 'two' }),
        way('b', { from: ['two'], to: 'one' }),
        way('c', { from: ['two'], to: 'two' }),
    ];
    const drawn = layout(
        [
            at('one', { x: 0, y: 200 }),
            at('two', { x: 300, y: 0 }),
            at('new', {}),
        ],
        ways,
    );
    expect(drawn.boxes.map((b) => [b.x, b.y])).toEqual([
        [0, 200],
        [300, 0],
        [510, 0],
    ]);
    // There and back are two lines, not one over the other.
    expect(drawn.arcs).toHaveLength(2);
    expect(drawn.arcs[0]?.path).not.toBe(drawn.arcs[1]?.path);
    // Each begins at the edge of its box and ends just before the other one, so that the arrow is seen.
    const ends = drawn.arcs.map((a) =>
        (a.path.match(/-?\d+/g) ?? []).map(Number),
    );
    const off = (x: number, y: number, box?: { x: number; y: number }) =>
        Math.max(
            Math.abs(x - (box?.x ?? 0) - 75) - 75,
            Math.abs(y - (box?.y ?? 0) - 22) - 22,
        );

    for (const [i, [from, to]] of [
        [0, 1],
        [1, 0],
    ].entries()) {
        const [x1 = 0, y1 = 0, x2 = 0, y2 = 0] = ends[i] ?? [];
        expect(
            Math.abs(off(x1, y1, drawn.boxes[from ?? 0])),
        ).toBeLessThanOrEqual(1);
        expect(off(x2, y2, drawn.boxes[to ?? 0])).toBeGreaterThanOrEqual(1);
        expect(off(x2, y2, drawn.boxes[to ?? 0])).toBeLessThanOrEqual(6);
    }
    expect(drawn.right).toBe(660);
    expect(drawn.bottom).toBe(244);
    expect(boxAt(drawn.boxes, 310, 20)?.key).toBe('two');
    expect(boxAt(drawn.boxes, 200, 20)).toBeUndefined();
});
