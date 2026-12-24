/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { mount } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Details } from '../types';
import TaskTimer from './TaskTimer.vue';

vi.mock('@inertiajs/vue3', () => ({
    Link: { props: ['href'], template: '<a :href="href"><slot /></a>' },
    useForm: (values: object) => ({ ...values, errors: {}, processing: false }),
}));
vi.mock('@/i18n/formats', () => ({ formatDateTime: (at: string) => at }));

const roles = [
    { id: 'a', name: 'Lead' },
    { id: 'b', name: 'Trainer' },
];

function shown(
    timer: Details['time']['timer'],
    more: { role?: string; roles?: typeof roles } = {},
) {
    return mount(TaskTimer, {
        props: {
            issue: { id: 'x', time: { timer, roles: more.roles ?? [] } },
            role: more.role,
        } as never,
        global: { mocks: { $t: (id: string) => id } },
    });
}

describe('the timer on a task', () => {
    beforeEach(() => vi.useFakeTimers({ now: new Date(2026, 11, 7, 8, 0) }));
    afterEach(() => vi.useRealTimers());

    it('says that a timer runs since another day, here and elsewhere', () => {
        const friday = new Date(2026, 11, 4, 16, 0).toISOString();
        const today = new Date(2026, 11, 7, 7, 30).toISOString();
        const old = (at: string, here: boolean) =>
            shown({ here, started_at: at })
                .find('[data-test="task-timer-old"]')
                .exists();

        expect(old(friday, true)).toBe(true);
        expect(old(friday, false)).toBe(true);
        expect(old(today, true)).toBe(false);
    });

    it('offers the job role only where nothing beside it does', () => {
        const choice = (role?: string) =>
            shown(null, { roles, role }).find('[name="timer_role"]').exists();

        expect(choice()).toBe(true);
        expect(choice('a')).toBe(false);
        expect(shown(null).find('[name="timer_role"]').exists()).toBe(false);
    });
});
