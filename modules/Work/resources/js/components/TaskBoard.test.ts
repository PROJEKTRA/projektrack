/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { mount } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { useBundle } from '@/i18n/strings';
import type { Row } from '../types';
import TaskBoard from './TaskBoard.vue';

const post = vi.hoisted(() => vi.fn());

vi.mock('@inertiajs/vue3', () => ({
    router: { post },
    Link: { props: ['href'], template: '<a><slot /></a>' },
}));

const row = {
    id: '01card',
    key: 'P-1',
    title: 'Card',
    project: 'Portal',
    category: 'todo',
    status_name: 'Open',
    assignee: null,
    due_date: '2026-12-13',
} as Row;

/* jsdom has no touch events and no layout: the finger is told where it is. */
function finger(on: Element, type: string): void {
    const at = [{ clientX: 100, clientY: 100 }];
    on.dispatchEvent(
        Object.assign(new Event(type, { bubbles: true, cancelable: true }), {
            touches: type === 'touchend' ? [] : at,
            changedTouches: at,
        }),
    );
}

function board() {
    return mount(TaskBoard, {
        attachTo: document.body,
        props: {
            rows: [row],
            moves: { '01card': { done: 'done' } },
            today: '2026-12-13',
        },
        global: { mocks: { $t: (key: string) => key } },
    });
}

describe('task board', () => {
    afterEach(() => {
        vi.useRealTimers();
        document.body.innerHTML = '';
    });

    it('moves a card a finger holds and drags to another column', () => {
        vi.useFakeTimers();
        const w = board();
        const card = w.get('[data-test="card"]').element;
        const done = w.get('[data-test="board-done"]').element;
        document.elementFromPoint = () => done;

        finger(card, 'touchstart');
        vi.advanceTimersByTime(400);
        finger(card, 'touchmove');
        finger(card, 'touchend');

        expect(post).toHaveBeenCalledWith(
            expect.any(String),
            { status: 'done' },
            expect.anything(),
        );
    });

    it('takes the day from the company, not from the browser', () => {
        // Due on the day it is: not late, whatever the clock of this machine says.
        expect(board().text()).not.toContain('work:board.late');
    });

    it('is named by what the button shows, for those who say it aloud', () => {
        const button = board().get('[data-test="move"]');

        // A label of its own would hide the visible words (WCAG 2.5.3).
        expect(button.attributes('aria-label')).toBeUndefined();
        expect(button.text()).toMatch(/^work:board.move_to.*work:board.move$/s);
    });

    const of = (id: string, more: Partial<Row>) =>
        ({ ...row, id, title: id, ...more }) as Row;
    const names = (w: ReturnType<typeof board>) =>
        w.findAll('[data-test="lane"]').map((h) => h.text());

    it('has one row per priority, also while the rows are not yet sorted', async () => {
        useBundle({
            locale: 'en',
            dir: 'ltr',
            version: 'board',
            messages: {
                'work:priority.high': 'High',
                'work:priority.low': 'Low',
                'work:priority.normal': 'Normal',
            },
            sources: {},
            reserved: {},
        });
        const rows = ['low', 'high', 'low', 'normal'].map((priority, i) =>
            of(`c${i}`, { priority }),
        );
        const w = board();
        await w.setProps({ rows });
        // The chosen order shows before the sorted rows arrive.
        await w.setProps({ sort: 'priority' });
        await w.setProps({ rows: [rows[1], rows[3], rows[0], rows[2]] });

        expect(names(w)).toHaveLength(3);
        expect(w.findAll('[data-test="card"]')).toHaveLength(4);
    });

    it('keeps two projects or two people of one name apart', async () => {
        const w = board();
        await w.setProps({
            sort: 'project',
            rows: [
                of('a', { project_id: 'p1', project: 'Web' }),
                of('b', { project_id: 'p2', project: 'App' }),
                of('c', { project_id: 'p3', project: 'Web' }),
            ],
        });
        expect(names(w)).toEqual(['Web', 'App', 'Web']);

        await w.setProps({
            sort: 'assignee',
            rows: [
                of('a', { assignee: { id: 'u1', name: 'Ana' } }),
                of('b', { assignee: { id: 'u2', name: 'Ana' } }),
            ],
        });
        expect(names(w)).toEqual(['Ana', 'Ana']);
    });

    it('scrolls the row a finger drags in', async () => {
        const cell = board().get('[data-test="board-done"]').element;

        // Dragging to the edge scrolls the parent of the cell.
        expect(cell.parentElement?.className).toContain('overflow-x-auto');
    });

    it('has no list that moves a card at the first arrow key', () => {
        expect(board().find('select').exists()).toBe(false);
    });
});
