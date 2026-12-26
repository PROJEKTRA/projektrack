/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { mount } from '@vue/test-utils';
import { expect, it, vi } from 'vitest';
import { nextTick, reactive } from 'vue';
import Approvals from './Approvals.vue';

const forms: { errors: Record<string, string> }[] = [];

vi.mock('@inertiajs/vue3', () => ({
    Head: { render: () => null },
    router: { get: vi.fn() },
    useForm: (data: Record<string, unknown>) => {
        const form = reactive({ ...data, errors: {}, processing: false });
        forms.push(form);

        return form;
    },
}));
vi.mock('@/i18n/strings', () => ({ t: (id: string) => id }));
vi.mock('@/i18n/formats', () => ({
    formatDay: (date: string) => date,
    formatMonth: (month: string) => month,
}));

it('says why a decision was refused, also when the month is locked', async () => {
    const page = mount(Approvals, {
        props: {
            people: [],
            months: [],
            filters: { person: '', month: '' },
            left: 0,
            seen: '2026-12-01T10:00:00Z',
            entries: [
                {
                    id: 'e1',
                    date: '2026-11-02',
                    user: 'Ana',
                    project: 'One',
                    package: 'Work',
                    duration_minutes: 60,
                    billable_minutes: 60,
                    description: null,
                    rate_by_hand: false,
                },
            ],
        },
        global: { mocks: { $t: (id: string) => id } },
    });
    forms.forEach((form) => (form.errors = { date: 'November is locked' }));
    await nextTick();
    expect(page.text()).toContain('November is locked');
});

it('says whose deputy the person is, above the list and at each entry (S-1844)', () => {
    const entry = {
        id: 'e1',
        date: '2026-08-04',
        user: 'Sara',
        project: 'One',
        package: 'Work',
        duration_minutes: 60,
        billable_minutes: 60,
        description: null,
        rate_by_hand: false,
    };
    const page = (more: object) =>
        mount(Approvals, {
            props: {
                people: [],
                months: [],
                filters: { person: '', month: '' },
                left: 0,
                seen: '',
                entries: [
                    { ...entry, for: 'Amra' },
                    { ...entry, id: 'e2' },
                ],
                ...more,
            },
            global: {
                mocks: {
                    $t: (id: string, args?: object) =>
                        id + JSON.stringify(args ?? ''),
                },
            },
        });
    const shown = page({ standsFor: [{ name: 'Amra', until: '2026-08-14' }] });
    expect(shown.find('[data-test="stands-for"]').text()).toContain(
        'Amra (2026-08-14)',
    );
    expect(shown.findAll('[data-test="entry-for"]')).toHaveLength(1);
    expect(
        page({ standsFor: [] }).find('[data-test="stands-for"]').exists(),
    ).toBe(false);
});
