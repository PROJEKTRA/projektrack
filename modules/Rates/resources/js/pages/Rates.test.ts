// Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
// SPDX-License-Identifier: AGPL-3.0-only
// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { expect, it, vi } from 'vitest';
import FormDialog from '@/components/FormDialog.vue';
import TextField from '@/components/TextField.vue';
import Rates from './Rates.vue';

vi.mock('@/i18n/strings', () => ({ t: (key: string) => key }));
vi.mock('@/i18n/formats', () => ({
    formatDay: (v: string) => v,
    formatMoney: (v: number) => String(v),
    formatsMeta: () => ({ locale: 'bs-BA', numberLocale: 'bs-BA' }),
    numberLocale: () => 'bs-BA',
}));

const post = vi.hoisted(() => vi.fn());
vi.mock('@inertiajs/vue3', async (actual) => {
    const { reactive } = await import('vue');

    return {
        ...(await actual<Record<string, unknown>>()),
        useForm: (data: object) =>
            reactive({ ...data, errors: {}, processing: false, post }),
    };
});

it('asks once about an exchange rate of 1000 and more, as it was read (R30-113)', async () => {
    const page = mount(Rates, {
        shallow: true,
        props: {
            rules: [],
            exchange: [
                {
                    id: '1',
                    date: 'd',
                    from: 'EUR',
                    to: 'USD',
                    rate: '1173.0000',
                },
            ],
            kinds: ['sales'],
            scopes: [],
            choices: { job_role: [], project: [], user: [], customer: [] },
            currency: 'EUR',
            today: '2026-12-22',
            assignments: [],
        } as never,
        global: {
            mocks: { $t: (key: string) => key },
            stubs: { FormDialog: { template: '<div><slot /></div>' } },
        },
    });
    // Without a sign between the thousands, which reads like a decimal one.
    expect(page.text()).toContain('1 EUR = 1173,00 USD');

    const named = (name: string) => (f: { props: (key: string) => unknown }) =>
        f.props('name') === name;
    const dialog = page
        .findAllComponents(FormDialog)
        .find((d) => d.findAllComponents(TextField).some(named('rate_date')))!;
    const field = dialog.findAllComponents(TextField).find(named('rate'))!;
    const save = async (rate: string) => {
        field.vm.$emit('update:modelValue', rate);
        await page.vm.$nextTick();
        dialog.vm.$emit('submit');
        await page.vm.$nextTick();
    };
    await save('1173');
    expect(post).not.toHaveBeenCalled();
    expect(page.find('[data-test="large-rate"]').exists()).toBe(true);
    await save('1173');
    expect(post).toHaveBeenCalledTimes(1);
    await save('1.173');
    expect(post).toHaveBeenCalledTimes(2);
    expect(page.find('[data-test="large-rate"]').exists()).toBe(false);
});

it('leads to the page of the work roles instead of a list of its own (S-1746)', () => {
    const page = mount(Rates, {
        shallow: true,
        props: {
            rules: [],
            exchange: [],
            kinds: ['sales'],
            scopes: [],
            choices: { job_role: [{ value: 'a', text: 'Lead' }] },
            currency: 'EUR',
            today: '2026-12-22',
            assignments: [],
        } as never,
        global: {
            mocks: { $t: (key: string) => key },
            stubs: {
                Button: { template: '<div><slot /></div>' },
                Link: { template: '<a><slot /></a>' },
            },
        },
    });

    expect(page.get('[data-test="all-roles"]').text()).toBe('rates:roles.all');
    expect(page.find('[data-test="role-list"]').exists()).toBe(false);
});
