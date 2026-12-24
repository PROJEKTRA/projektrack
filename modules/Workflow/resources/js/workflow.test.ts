/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { expect, it } from 'vitest';
import { freeKey, layout, waysOut } from './workflow';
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
    expect(freeKey('status', [])).toBe('status_1');
    expect(freeKey('status', ['x', 'status_2', 'status_3'])).toBe('status_4');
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
