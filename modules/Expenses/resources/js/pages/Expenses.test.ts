// Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
// SPDX-License-Identifier: AGPL-3.0-only

import { router } from '@inertiajs/vue3';
import { shallowMount } from '@vue/test-utils';
import { expect, it, vi } from 'vitest';
import SelectField from '@/components/SelectField.vue';
import TextField from '@/components/TextField.vue';
import Expenses from './Expenses.vue';

vi.mock('@/i18n/strings', () => ({ t: (key: string) => key }));
vi.mock('@inertiajs/vue3', async (actual) => ({
    ...(await actual<Record<string, unknown>>()),
    usePage: () => ({ props: { country: 'DE' } }),
    router: { replace: vi.fn(), reload: vi.fn(), get: vi.fn() },
}));

const rate = (id: string, from = '2026-01-01', to: string | null = null) => ({
    id,
    type: 'mileage',
    name: id,
    rate: '0.3000',
    currency: 'EUR',
    valid_from: from,
    valid_to: to,
});

const open = (rates: ReturnType<typeof rate>[], manage = false) =>
    shallowMount(Expenses, {
        props: {
            month: '2027-01',
            previous: '2026-12',
            next: '2027-02',
            expenses: [],
            projects: [],
            rates,
            types: ['mileage'],
            rated: ['mileage'],
            currency: 'EUR',
            today: '2027-01-12',
            canSubmit: true,
            newDialog: true,
            tabs: { own: true, approve: false, manage },
        } as never,
        global: {
            mocks: {
                $t: (key: string) => key,
                $page: { props: { modules: [] } },
            },
            stubs: { FormDialog: { template: '<div><slot /></div>' } },
        },
    });

it('keeps the chosen rate while the day is being written (F2)', async () => {
    const page = open([rate('car'), rate('bicycle')]);
    await page.vm.$nextTick();
    const rates = () =>
        page
            .findAllComponents(SelectField)
            .find((f) => f.props('name') === 'rate_id')!;
    const day = page
        .findAllComponents(TextField)
        .find((f) => f.props('name') === 'spent_on')!;
    rates().vm.$emit('update:modelValue', 'bicycle');
    await page.vm.$nextTick();
    for (const value of ['', '2027-01-11']) {
        day.vm.$emit('update:modelValue', value);
        await page.vm.$nextTick();
    }
    expect(rates().props('modelValue')).toBe('bicycle');
});

it.each([
    [true, 'expenses:errors.rate_own'],
    [false, 'expenses:errors.rate'],
])(
    'says where a rate is missing to who may add one (%s), and the others whom to ask',
    async (manage, words) => {
        const page = open([], manage);
        await page.vm.$nextTick();
        expect(page.findAll('p.text-destructive').at(-1)!.text()).toBe(words);
    },
);

it('takes the rates and projects of a day only when it is written to the end (M1)', async () => {
    const page = open([
        rate('car'),
        rate('bicycle', '2026-12-10'),
        rate('old', '2026-01-01', '2026-12-05'),
    ]);
    await page.vm.$nextTick();
    const rates = () =>
        page
            .findAllComponents(SelectField)
            .find((f) => f.props('name') === 'rate_id')!;
    const day = page
        .findAllComponents(TextField)
        .find((f) => f.props('name') === 'spent_on')!;
    const write = async (value: string, done = false) => {
        day.vm.$emit('update:modelValue', value);
        await page.vm.$nextTick();

        if (done) {
            await day.trigger('change');
        }
    };
    vi.mocked(router.reload).mockClear();
    await write('2026-12-15', true);
    rates().vm.$emit('update:modelValue', 'bicycle');
    // On the way from 15 to 16 December the field reads as 1 December for a moment.
    await write('2026-12-01');
    await write('2026-12-16', true);
    expect(rates().props('modelValue')).toBe('bicycle');
    expect(vi.mocked(router.reload).mock.calls.map((c) => c[0]?.data)).toEqual([
        { on: '2026-12-15' },
        { on: '2026-12-16' },
    ]);
    await write('2026-12-01', true);
    expect(rates().props('modelValue')).toBe('car');
});
