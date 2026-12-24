/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { router } from '@inertiajs/vue3';
import TaskPanel from './TaskPanel.vue';
import type { Opened, Row } from '../types';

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

const opened = {
    ...pending,
    type: 'Task',
    status_name: 'Open',
    priority: 'normal',
    priorities: ['high', 'normal', 'low'],
    assignee: null,
    people: [],
    due_date: null,
    description: null,
    checklist: [],
    comments: [],
    transitions: [],
    time: { book: false },
    version: 1,
    may: { assign: false, edit: true, comment: false },
} as unknown as Opened;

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

    it('puts the typed date back to the stored one when a save is refused', async () => {
        vi.mocked(router.patch).mockImplementation(((
            _url: string,
            _data: unknown,
            options: {
                onError: (e: Record<string, string>) => void;
                onFinish: () => void;
            },
        ) => {
            options.onError({ priority: 'Changed by somebody else.' });
            options.onFinish();
        }) as never);
        const w = mount(TaskPanel, {
            attachTo: document.body,
            props: { issue: opened, pending: null },
            global: { mocks: { $t: (id: string) => id } },
        });
        await flushPromises();

        const date = () =>
            document.querySelector<HTMLInputElement>('input[name="due_date"]')!;
        date().value = '2027-01-01';
        date().dispatchEvent(new Event('input', { bubbles: true }));
        await flushPromises();
        date().dispatchEvent(new FocusEvent('focusout', { bubbles: true }));
        await flushPromises();

        expect(router.patch).toHaveBeenCalledOnce();
        expect(date().value).toBe('');
        expect(document.body.textContent).toContain(
            'Changed by somebody else.',
        );
        w.unmount();
    });

    it('closes the panel at once on Escape while the task of the address is still there', async () => {
        const w = mount(TaskPanel, {
            attachTo: document.body,
            props: { issue: opened, pending: null },
            global: { mocks: { $t: (id: string) => id } },
        });
        await flushPromises();
        expect(
            document.querySelector('[data-test="task-panel"]'),
        ).not.toBeNull();

        document.dispatchEvent(
            new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }),
        );
        await flushPromises();

        expect(w.emitted('close')).toHaveLength(1);
        expect(document.querySelector('[data-test="task-panel"]')).toBeNull();
        w.unmount();
    });
});
