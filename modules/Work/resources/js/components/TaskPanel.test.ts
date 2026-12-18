/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import TaskPanel from './TaskPanel.vue';
import type { Row } from '../types';

// Stand-ins for the Inertia pieces, not components of the app.
vi.mock('@inertiajs/vue3', () => ({
    router: { patch: vi.fn(), post: vi.fn() },
    Link: { props: ['href'], template: '<a :href="href"><slot /></a>' },
    useForm: () => ({
        body: '',
        errors: {},
        processing: false,
        reset: vi.fn(),
        clearErrors: vi.fn(),
        post: vi.fn(),
    }),
}));

const pending = {
    id: 'task-1',
    key: 'GG-1',
    title: 'Write the plan',
    project: 'GG Operations',
} as Row;

afterEach(() => {
    document.body.innerHTML = '';
});

describe('task panel', () => {
    it('opens at once with key and title of the chosen task and says it is loading', async () => {
        const w = mount(TaskPanel, {
            attachTo: document.body,
            props: { issue: null, pending: null },
            global: { mocks: { $t: (id: string) => id } },
        });
        await flushPromises();
        await w.setProps({ issue: null, pending });
        await flushPromises();

        const panel = document.querySelector('[data-test="task-panel"]');

        expect(panel).not.toBeNull();
        expect(panel?.textContent).toContain('GG-1');
        expect(panel?.textContent).toContain('Write the plan');
        expect(
            document.querySelector('[data-test="task-panel-loading"]')
                ?.textContent,
        ).toContain('work:panel.loading');
        w.unmount();
    });

    it('closes at once on Escape, before the server has answered', async () => {
        const w = mount(TaskPanel, {
            attachTo: document.body,
            props: { issue: null, pending: null },
            global: { mocks: { $t: (id: string) => id } },
        });
        await w.setProps({ issue: null, pending });
        await flushPromises();

        document.dispatchEvent(
            new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }),
        );
        await flushPromises();

        expect(w.emitted('close')).toHaveLength(1);
        w.unmount();
    });
});
