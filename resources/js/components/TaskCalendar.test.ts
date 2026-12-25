/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import TaskCalendar from '../../../modules/Work/resources/js/components/TaskCalendar.vue';

const patch = vi.hoisted(() => vi.fn());

vi.mock('@inertiajs/vue3', async () => {
    const { defineComponent, h } = await import('vue');

    return {
        Link: defineComponent({
            setup:
                (_, { slots }) =>
                () =>
                    h('a', slots.default?.()),
        }),
        router: { patch },
    };
});
vi.mock('@/i18n/strings', () => ({ t: (id: string) => id }));
vi.mock('@/i18n/formats', () => ({
    formatPlain: (n: number) => String(n),
    formatDay: (date: string) => date,
    formatMonth: (month: string) => month,
}));

const finger = (x = 100, y = 300) => ({
    touches: [{ clientX: x, clientY: y }],
    changedTouches: [{ clientX: x, clientY: y }],
});

describe('the calendar of tasks under a finger', () => {
    it('gives a task the day it is carried to', async () => {
        vi.useFakeTimers();
        const wrapper = mount(TaskCalendar, {
            props: {
                rows: [
                    {
                        id: 'a',
                        key: 'P-1',
                        title: 'A',
                        project_id: 'p',
                        due_date: '2026-12-17',
                        version: 3,
                        category: 'todo',
                    },
                ] as never,
                month: '2026-12',
                today: '2026-12-17',
                editable: ['p'],
            },
            global: { mocks: { $t: (id: string) => id } },
        });
        const day = wrapper.get('[data-test="day-2026-12-21"]').element;
        document.elementFromPoint = () => day;
        window.scrollBy = vi.fn();

        const task = wrapper.get('a');
        await task.trigger('touchstart', finger());
        vi.advanceTimersByTime(400);
        await task.trigger('touchmove', finger(400, 500));
        await task.trigger('touchend', finger(400, 500));

        expect(patch).toHaveBeenCalledWith(
            expect.anything(),
            { due_date: '2026-12-21', version: 3 },
            expect.anything(),
        );
        vi.useRealTimers();
    });
});
