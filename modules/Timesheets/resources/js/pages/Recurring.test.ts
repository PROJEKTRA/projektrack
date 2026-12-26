/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { reactive } from 'vue';
import Recurring from './Recurring.vue';

const post = vi.hoisted(() => vi.fn());

// Stand-ins for the Inertia pieces, not components of the app.
vi.mock('@inertiajs/vue3', () => ({
    Head: { template: '<i />' },
    Link: { props: ['href'], template: '<a :href="href"><slot /></a>' },
    router: { delete: vi.fn() },
    useForm: (data: Record<string, unknown>) => {
        let change = (d: Record<string, unknown>): unknown => d;
        const form = reactive({
            ...data,
            errors: {},
            processing: false,
            reset: vi.fn(),
            transform(by: typeof change) {
                change = by;

                return form;
            },
            post(url: string) {
                const sent = Object.fromEntries(
                    Object.keys(data).map((k) => [
                        k,
                        (form as Record<string, unknown>)[k],
                    ]),
                );
                post(url, change(sent));
            },
        });

        return form;
    },
}));
vi.mock('@/i18n/strings', () => ({ t: (id: string) => id }));
vi.mock('@/i18n/formats', () => ({
    formatsMeta: () => ({
        locale: 'en-GB',
        timeZone: 'UTC',
        datePattern: null,
    }),
    formatDay: (date: string) => date,
}));

const proposal = {
    date: '2026-12-02',
    package: '1 Build',
    project: 'GG',
    minutes: 30,
    description: null,
};

function page(proposals: unknown[] = []) {
    return mount(Recurring, {
        props: {
            rules: [],
            proposals,
            packages: [
                { value: 'p1:r1', text: 'GG: 1 Build · Lead' },
                { value: 'p1:r2', text: 'GG: 1 Build · Developer' },
            ],
            today: '2026-12-02',
        } as never,
        global: {
            mocks: {
                $t: (id: string, with_?: Record<string, unknown>) =>
                    [id, ...Object.values(with_ ?? {})].join(' '),
            },
            stubs: {
                Heading: true,
                TimesheetTabs: true,
                FormDialog: {
                    emits: ['submit'],
                    template:
                        '<form data-test="new" @submit.prevent="$emit(\'submit\')"><slot /></form>',
                },
            },
        },
    });
}

describe('recurring bookings (S-1750)', () => {
    beforeEach(() => post.mockClear());

    it('sends the job role chosen with the work package', async () => {
        const w = page();
        await w.get('select[name=work_package_id]').setValue('p1:r2');
        await w.get('[data-test="new"]').trigger('submit');

        const sent = post.mock.calls[0]?.[1];
        expect(sent).toMatchObject({
            work_package_id: 'p1',
            job_role_id: 'r2',
            minutes: 15,
        });
        expect(sent).not.toHaveProperty('row');
    });

    it('says which job role was taken away and leaves its time out of what is booked', async () => {
        const w = page([
            { ...proposal, rule_id: 'a', role: 'Lead', role_gone: false },
            { ...proposal, rule_id: 'b', role: 'Tester', role_gone: true },
            {
                ...proposal,
                rule_id: 'c',
                role: 'Lead',
                role_gone: true,
                role_off: true,
            },
        ]);

        expect(
            w.findAll('[data-test="proposal-role-gone"]').map((e) => e.text()),
        ).toEqual([
            'timesheets:recurring.role_gone Tester',
            'timesheets:recurring.role_off Lead',
        ]);
        await w.get('[data-test="book-proposals"]').trigger('click');
        expect(post.mock.calls[0]?.[1]).toEqual({
            items: [{ rule_id: 'a', date: '2026-12-02' }],
            book: true,
        });
    });
});
