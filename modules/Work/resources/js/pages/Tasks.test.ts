/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import Tasks from './Tasks.vue';

// Stand-ins for the Inertia pieces, not components of the app.
vi.mock('@inertiajs/vue3', () => ({
    Head: { template: '<i />' },
    Link: { props: ['href'], template: '<a :href="href"><slot /></a>' },
    router: { get: vi.fn(), patch: vi.fn() },
    usePage: () => ({ props: { auth: { permissions: [] } } }),
    useForm: () => ({ errors: {}, processing: false }),
}));
vi.mock('@/i18n/strings', () => ({ t: (id: string) => id }));
vi.mock('vue-sonner', () => ({ toast: { error: vi.fn(), success: vi.fn() } }));

function mountTasks(filters: Record<string, string> = {}) {
    return mount(Tasks, {
        props: {
            projects: [],
            project: null,
            creatable: [],
            editable: [],
            bulk: false,
            kept: [],
            pqlError: null,
            filters,
            issues: [],
            page: 1,
            pages: 1,
            total: 0,
            options: null,
            view: '',
            month: '2026-12',
            today: '2026-12-18',
        } as never,
        global: {
            mocks: { $t: (id: string) => id },
            stubs: {
                Heading: true,
                TaskPanel: true,
                TaskDialog: true,
                BulkDialog: true,
                FilterBar: true,
                ShortcutHelp: true,
                EmptyState: true,
            },
        },
    });
}

describe('task list filters', () => {
    it('keeps search, project and status in view and folds the rest behind one button', async () => {
        const w = mountTasks({ priority: 'high', sort: 'due' });
        const button = w.get('[data-test="more-filters"]');

        // At every width: ten filters took half of a tablet.
        expect(w.get('form .hidden').classes()).toEqual(['hidden']);
        expect(button.attributes('aria-expanded')).toBe('false');
        expect(button.text()).toBe('work:filter.more');

        // Enter opens it too, and does not search as in the fields.
        const enter = new KeyboardEvent('keydown', {
            key: 'Enter',
            bubbles: true,
            cancelable: true,
        });
        button.element.dispatchEvent(enter);
        expect(enter.defaultPrevented).toBe(false);

        await button.trigger('click');

        expect(button.attributes('aria-expanded')).toBe('true');
        expect(w.find('form .contents').exists()).toBe(true);
    });

    it('lets the person switch the view with tabs that keep their test names', () => {
        const w = mountTasks();

        expect(
            ['list', 'board', 'calendar', 'timeline'].map((v) =>
                w.find(`[data-test="view-${v}"]`).exists(),
            ),
        ).toEqual([true, true, true, true]);
        expect(
            w.get('[data-test="view-list"]').attributes('aria-pressed'),
        ).toBe('true');
    });
});
