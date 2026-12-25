// Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
// SPDX-License-Identifier: AGPL-3.0-only

import { mount } from '@vue/test-utils';
import { expect, it, vi } from 'vitest';
import TextField from '@/components/TextField.vue';
import Accounting from './Accounting.vue';

vi.mock('@/i18n/strings', () => ({ t: (key: string) => key }));
vi.mock('@inertiajs/vue3', () => ({
    Head: { render: () => null },
    Link: { template: '<a><slot /></a>' },
    router: { get: vi.fn() },
    usePage: () => ({ props: {} }),
}));

it('gives no file while a day of the period is missing (F3)', async () => {
    const page = mount(Accounting, {
        props: {
            from: '2027-01-01',
            to: '2027-01-31',
            entries: [],
            totals: [],
            formats: ['csv'],
            companies: [{ value: 'c1', text: 'Client' }],
            salesTax: null,
            currency: 'EUR',
        } as never,
        global: {
            mocks: { $t: (key: string) => key },
            stubs: { InvoiceTabs: true, SelectField: true },
        },
    });
    const links = () =>
        ['export-csv', 'statement'].map((name) =>
            page.get(`[data-test="${name}"]`).attributes('href'),
        );
    expect(links().every((href) => href?.includes('to=2027-01-31'))).toBe(true);
    page.findAllComponents(TextField)[1]!.vm.$emit('update:modelValue', '');
    await page.vm.$nextTick();
    expect(links()).toEqual([undefined, undefined]);
});
