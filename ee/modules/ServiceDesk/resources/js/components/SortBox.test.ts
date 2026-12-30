// Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
// Proprietary. Not part of the Community Edition.

import { mount } from '@vue/test-utils';
import { beforeEach, expect, it, vi } from 'vitest';
import type { RequestSorting } from '../types';
import SortBox from './SortBox.vue';

const { visit } = vi.hoisted(() => ({ visit: vi.fn() }));

vi.mock('@inertiajs/vue3', () => ({ router: { visit } }));
vi.mock('@/i18n/strings', () => ({ t: (key: string) => key }));

const some = (more: Partial<RequestSorting> = {}): RequestSorting => ({
    state: 'proposed',
    rule: null,
    by: null,
    proposed: {
        kind: { id: 'k', name: 'Incident' },
        queue: null,
        priority: 'high',
    },
    set: {},
    unsure: ['queue'],
    reason: 'It stands still.',
    undo: false,
    choices: {
        kind: [{ value: 'k', text: 'Incident' }],
        queue: [{ value: 'q', text: 'Support' }],
        priority: [{ value: 'low', text: 'Low' }],
    },
    ...more,
});
const show = (sorting: RequestSorting | null, may = false) =>
    mount(SortBox, {
        props: { id: 'r', sorting, may },
        global: { mocks: { $t: (key: string) => key } },
    });
const has = (box: ReturnType<typeof show>, name: string) =>
    box.find(`[data-test=${name}]`).exists();

beforeEach(() => visit.mockReset());

it('takes a proposal as it is with one click, and says what AI is not sure of', async () => {
    const box = show(some());
    expect(box.get('[data-test=sort-kind]').text()).toBe('Incident');
    expect(box.get('[data-test=sort-unsure]').text()).toBe(
        'servicedesk:field.queue',
    );
    expect(has(box, 'sort-undo')).toBe(false);
    await box.get('[data-test=sort-accept]').trigger('click');
    expect(visit.mock.calls[0][1]).toMatchObject({
        method: 'put',
        data: { kind: 'k', queue: null, priority: 'high' },
    });
});

it('lets a person undo what was set by itself, and only read it without the right', () => {
    const set = some({ state: 'set', rule: 'Rule 1', undo: true });
    expect(has(show(set), 'sort-undo')).toBe(true);
    expect(has(show(set), 'sort-accept')).toBe(false);
    const read = show({ ...set, undo: false, choices: null });
    expect(read.text()).toContain('servicedesk:sort.rule');
    expect(read.findAll('button').length).toBe(1);
});

it('is not there without a proposal for who may not ask', () => {
    expect(has(show(null), 'sorting')).toBe(false);
    expect(has(show(some({ state: 'undone' })), 'sorting')).toBe(false);
    expect(has(show(null, true), 'sort-ask')).toBe(true);
});
