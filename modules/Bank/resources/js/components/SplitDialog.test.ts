// Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
// SPDX-License-Identifier: AGPL-3.0-only

import { mount } from '@vue/test-utils';
import { beforeEach, expect, it, vi } from 'vitest';
import SplitDialog from './SplitDialog.vue';
import { formatDay } from '@/i18n/formats';

const inertia = vi.hoisted(() => ({
    posted: [] as { url: string; data: Record<string, unknown> }[],
    reload: vi.fn(),
}));
vi.mock('@inertiajs/vue3', async () => {
    const { reactive } = await import('vue');

    return {
        router: { reload: inertia.reload },
        useForm: (initial: Record<string, unknown>) => {
            const form: Record<string, unknown> = reactive({
                ...initial,
                errors: {},
                processing: false,
                post: (url: string) =>
                    inertia.posted.push({
                        url,
                        data: JSON.parse(
                            JSON.stringify({ allocations: form.allocations }),
                        ),
                    }),
            });

            return form;
        },
    };
});
vi.mock('@/i18n/strings', () => ({
    t: (key: string, values?: Record<string, unknown>) =>
        `${key} ${Object.values(values ?? {}).join(' ')}`,
}));

beforeEach(() => {
    inertia.posted = [];
    inertia.reload.mockClear();
});

const invoices = [
    { id: 'i1', number: 'INV-1', customer: 'Alpha', open_minor: 11900 },
    { id: 'i2', number: 'INV-2', customer: 'Beta', open_minor: 20000 },
    { id: 'i3', number: 'INV-3', customer: 'Gamma', open_minor: 500 },
];

const dialog = () =>
    mount(SplitDialog, {
        props: {
            currency: 'EUR',
            transaction: {
                id: 't1',
                amount_minor: 30000,
                matches: [{ amount_minor: 5000 }],
                counterparty: 'Payer',
                reference: 'Two invoices',
            },
            invoices,
        },
        global: {
            mocks: {
                $t: (key: string, values?: Record<string, unknown>) =>
                    `${key} ${Object.values(values ?? {}).join(' ')}`,
            },
            stubs: {
                FormDialog: {
                    // Declared, or the listener would also sit on the form itself.
                    emits: ['submit'],
                    template:
                        '<form @submit.prevent="$emit(\'submit\')"><slot /></form>',
                },
            },
        },
    });

const amount = (wrapper: ReturnType<typeof dialog>, id: string) =>
    wrapper.get<HTMLInputElement>(`input[name="${id}"]`);

it('asks for the open invoices and finds them by number or customer (S-1728)', async () => {
    const wrapper = dialog();
    expect(inertia.reload).toHaveBeenCalledWith({ only: ['openInvoices'] });
    expect(wrapper.findAll('[data-test="split-add"]')).toHaveLength(3);

    await wrapper.get('input[name="search"]').setValue('bet');
    const found = wrapper.findAll('[data-test="split-add"]');
    expect(found).toHaveLength(1);
    expect(found[0].text()).toContain('INV-2');

    await wrapper.get('input[name="search"]').setValue('inv-3');
    expect(wrapper.get('[data-test="split-add"]').text()).toContain('Gamma');
});

it('starts each amount with what fits, shows what is left and sends whole minor units', async () => {
    const wrapper = dialog();
    // 300.00 with 50.00 already matched: 250.00 are left.
    expect(wrapper.get('[data-test="split-left"]').text()).toContain('250.00');

    await wrapper.findAll('[data-test="split-add"]')[0].trigger('click');
    expect(amount(wrapper, 'i1').element.value).toBe('119.00');
    await wrapper.findAll('[data-test="split-add"]')[0].trigger('click');
    // What is left, not all that is open.
    expect(amount(wrapper, 'i2').element.value).toBe('131.00');

    // A decimal comma, and a value a float would get wrong (1.13 * 100).
    await amount(wrapper, 'i2').setValue('1,13');
    expect(wrapper.get('[data-test="split-left"]').text()).toContain('129.87');

    await wrapper.get('form').trigger('submit');
    expect(inertia.posted).toHaveLength(1);
    expect(inertia.posted[0].url).toContain('t1');
    expect(inertia.posted[0].data).toEqual({
        allocations: [
            { invoice_id: 'i1', amount_minor: 11900 },
            { invoice_id: 'i2', amount_minor: 113 },
        ],
    });
});

it('sends nothing that the server would refuse and says why', async () => {
    const wrapper = dialog();
    const submit = () => wrapper.get('form').trigger('submit');

    await submit();
    expect(wrapper.text()).toContain('bank:split.choose');

    await wrapper.findAll('[data-test="split-add"]')[0].trigger('click');
    for (const text of ['', '0', '1.005', '-1', '1.000,00']) {
        await amount(wrapper, 'i1').setValue(text);
        await submit();
        expect(wrapper.text()).toContain('bank:split.invalid');
    }

    await amount(wrapper, 'i1').setValue('119.01');
    await submit();
    expect(wrapper.text()).toContain('bank:split.above_open');

    await amount(wrapper, 'i1').setValue('119');
    await wrapper.findAll('[data-test="split-add"]')[0].trigger('click');
    await amount(wrapper, 'i2').setValue('131.01');
    await submit();
    expect(wrapper.get('[data-test="split-left"]').text()).toContain(
        'bank:split.too_much',
    );
    expect(inertia.posted).toHaveLength(0);

    // Removing one makes the rest fit again.
    await wrapper.findAll('[data-test="split-remove"]')[1].trigger('click');
    await submit();
    expect(inertia.posted).toHaveLength(1);
});

it('follows the list the server sends again, and says when it is not complete', async () => {
    const wrapper = dialog();
    await wrapper.setProps({ invoices });
    const rows = () => wrapper.findAll('[data-test="split-row"]');
    (wrapper.vm as unknown as { add: (i: unknown) => void }).add(invoices[0]);
    (wrapper.vm as unknown as { add: (i: unknown) => void }).add(invoices[1]);
    await wrapper.vm.$nextTick();
    expect(rows()).toHaveLength(2);

    // After a refusal: the first is partly paid meanwhile, the second paid in full.
    await wrapper.setProps({
        invoices: [{ ...invoices[0], open_minor: 1900 }],
    });
    expect(rows()).toHaveLength(1);
    expect(rows()[0].text()).toContain('19');
    expect(wrapper.find('[data-test="split-incomplete"]').exists()).toBe(false);

    await wrapper.setProps({
        invoices: Array.from({ length: 1000 }, (_, n) => ({
            ...invoices[0],
            id: `x${n}`,
        })),
    });
    expect(wrapper.find('[data-test="split-incomplete"]').exists()).toBe(true);
});

it('takes an invoice of the other currency at what pays it, with the rate and the booking day (S-1728)', async () => {
    const wrapper = dialog();
    await wrapper.setProps({
        currency: 'BAM',
        transaction: {
            id: 't1',
            amount_minor: 30000,
            matches: [],
            counterparty: 'Payer',
            reference: null,
            booked_on: '2026-11-05',
        },
        invoices: [
            {
                id: 'e1',
                number: 'INV-9',
                customer: 'Alpha',
                open_minor: 11900,
                currency: 'EUR',
                due_minor: 23274,
                rate: '1.95583',
            },
        ],
    });

    await wrapper.get('[data-test="split-add"]').trigger('click');
    expect(amount(wrapper, 'e1').element.value).toBe('232.74');
    const row = wrapper.get('[data-test="split-row"]').text();
    expect(row).toMatch(/EUR\s119\.00/);
    expect(row).toContain('bank:split.converted');
    expect(row).toContain('1.95583');
    expect(row).toContain(formatDay('2026-11-05'));

    // More than pays it in full is allowed: the rest stays with the payment.
    await amount(wrapper, 'e1').setValue('235');
    expect(wrapper.text()).not.toContain('bank:split.above_open');
    expect(wrapper.get('[data-test="split-left"]').text()).toContain('67.26');

    // What goes to the server is what the screen counted: no more than pays it.
    await wrapper.get('form').trigger('submit');
    expect(inertia.posted[0].data).toEqual({
        allocations: [{ invoice_id: 'e1', amount_minor: 23274 }],
    });
});
