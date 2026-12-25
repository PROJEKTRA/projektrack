// Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
// SPDX-License-Identifier: AGPL-3.0-only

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

const rate = (id: string) => ({
    id,
    type: 'mileage',
    name: id,
    rate: '0.3000',
    currency: 'EUR',
    valid_from: '2026-01-01',
    valid_to: null,
});

it('keeps the chosen rate while the day is being written (F2)', async () => {
    const page = shallowMount(Expenses, {
        props: {
            month: '2027-01',
            previous: '2026-12',
            next: '2027-02',
            expenses: [],
            projects: [],
            rates: [rate('car'), rate('bicycle')],
            types: ['mileage'],
            rated: ['mileage'],
            currency: 'EUR',
            today: '2027-01-12',
            canSubmit: true,
            newDialog: true,
            tabs: { own: true, approve: false, manage: false },
        } as never,
        global: {
            mocks: { $t: (key: string) => key },
            stubs: { FormDialog: { template: '<div><slot /></div>' } },
        },
    });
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
