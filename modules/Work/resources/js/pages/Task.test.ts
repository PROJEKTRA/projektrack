/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { reactive } from 'vue';
import SelectField from '@/components/SelectField.vue';
import TextField from '@/components/TextField.vue';
import Task from './Task.vue';

const post = vi.hoisted(() => vi.fn());

// Stand-ins for the Inertia pieces, not components of the app.
vi.mock('@inertiajs/vue3', () => ({
    Head: { template: '<i />' },
    Link: { props: ['href'], template: '<a :href="href"><slot /></a>' },
    router: { patch: vi.fn(), post: vi.fn(), delete: vi.fn() },
    usePage: () => ({ props: { auth: { user: { id: 'u1' } } } }),
    useForm: (data: Record<string, unknown>) => {
        let change = (d: Record<string, unknown>): unknown => d;
        const form = reactive({
            ...data,
            errors: {},
            processing: false,
            transform(by: typeof change) {
                change = by;

                return form;
            },
            post(url: string) {
                post(url, change({ ...form }));
            },
        });

        return form;
    },
}));
vi.mock('@/i18n/strings', () => ({ t: (id: string) => id }));
vi.mock('vue-sonner', () => ({ toast: { error: vi.fn(), success: vi.fn() } }));

function mountTask(roles: { id: string; name: string }[]) {
    return mount(Task, {
        shallow: true,
        props: {
            issue: {
                id: 'i1',
                key: 'GG-1',
                title: 'Write the plan',
                labels: [],
                created_at: '2026-12-01T09:00:00Z',
                reporter: { id: 'u1', name: 'Ana' },
                assignee: null,
                transitions: [],
                children: [],
                checklist: [],
                links: [],
                comments: [],
                files: [],
                fields: [],
                history: [],
                watchers: [],
                estimate_minutes: null,
                may: {},
                time: {
                    minutes: 0,
                    book: true,
                    today: '2026-12-02',
                    roles,
                    rows: [],
                },
            },
            options: { people: [] },
            rules: [],
        } as never,
        global: {
            mocks: { $t: (id: string) => id },
            stubs: { SelectField: false, TextField: false },
        },
    });
}

async function book(w: ReturnType<typeof mountTask>) {
    w.findAllComponents(TextField)
        .find((f) => f.props('name') === 'hours')
        ?.vm.$emit('update:modelValue', '1:30');
    w.get('[data-test="book"]')
        .element.closest('form')
        ?.dispatchEvent(new Event('submit'));
    await w.vm.$nextTick();
}

describe('time on a task (S-1750)', () => {
    beforeEach(() => post.mockClear());

    it('offers the job roles with the usual one chosen, and sends the one picked', async () => {
        const w = mountTask([
            { id: 'r1', name: 'Lead' },
            { id: 'r2', name: 'Developer' },
        ]);
        const role = w.get<HTMLSelectElement>('select[name=job_role_id]');

        expect(role.element.value).toBe('r1');
        await book(w);
        await role.setValue('r2');
        await book(w);

        expect(post.mock.calls.map((c) => c[1])).toMatchObject([
            { job_role_id: 'r1', minutes: 90 },
            { job_role_id: 'r2', minutes: 90 },
        ]);
    });

    it('asks for no job role where there is nothing to choose', async () => {
        const w = mountTask([]);

        expect(w.findComponent(SelectField).exists()).toBe(false);
        await book(w);
        expect(post.mock.calls[0]?.[1]).toMatchObject({
            job_role_id: null,
            minutes: 90,
        });
    });

    it('puts status and assignee before the text in the page, so a tablet shows them first', () => {
        const html = mountTask([]).html();
        expect(html.indexOf('data-test="status"')).toBeGreaterThan(0);
        expect(html.indexOf('data-test="status"')).toBeLessThan(
            html.indexOf('rounded-card border'),
        );
    });
});
