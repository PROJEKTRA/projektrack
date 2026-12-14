/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { mount } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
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

    it('has no list that moves a card at the first arrow key', () => {
        expect(board().find('select').exists()).toBe(false);
    });
});
