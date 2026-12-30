// Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
// Proprietary. Not part of the Community Edition.
// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { expect, it, vi } from 'vitest';
import IncomingInvoices from './IncomingInvoices.vue';

vi.mock('@/i18n/strings', () => ({
    t: (key: string) => key,
    useStrings: () => ({ locale: { value: 'en' } }),
}));
vi.mock('@/i18n/formats', () => ({
    formatDay: (day: string) => day,
    formatMoney: (minor: number) => String(minor),
}));
vi.mock('@inertiajs/vue3', async () => ({
    ...(await vi.importActual<Record<string, unknown>>('@inertiajs/vue3')),
    Head: { render: () => null },
    Link: { template: '<a><slot /></a>' },
    usePage: () => ({ props: { modules: ['einvoice_inbound'] } }),
}));

const row = (id: string, payment: 'open' | 'paid' | null) => ({
    id,
    number: `R-${id}`,
    supplier: 'Papir d.o.o.',
    kind: 'invoice',
    issue_date: '2026-11-03',
    due_date: null,
    currency: 'BAM',
    gross_minor: 10000,
    status: 'received',
    problems: 0,
    by_hand: true,
    payment,
    paid_on: payment === 'paid' ? '2026-11-04' : null,
});
const page = (canPay: boolean) =>
    mount(IncomingInvoices, {
        props: {
            invoices: [
                row('1', 'open'),
                row('2', 'paid'),
                row('3', null),
                row('4', 'open'),
            ],
            open: false,
            canPay,
            today: '2026-11-05',
            currency: 'BAM',
            canReceive: false,
            canManageMailbox: false,
            mailboxFails: false,
        },
        global: {
            mocks: { $t: (key: string) => key },
            stubs: {
                InboundTabs: true,
                MarkPaid: {
                    props: ['ids'],
                    emits: ['paid'],
                    template:
                        '<button data-test="pay" @click="$emit(\'paid\')">{{ ids.join() }}</button>',
                },
            },
        },
    });

it('offers only open invoices to be marked paid, one by one or all at once (S-1754)', async () => {
    const wrapper = page(true);
    expect(wrapper.findAll('[data-test="choose"]')).toHaveLength(2);

    await wrapper.findAll('[data-test="choose"]')[1].setValue(true);
    expect(wrapper.get('[data-test="pay"]').text()).toBe('4');
    await wrapper.get('[data-test="choose-all"]').setValue(true);
    expect(wrapper.get('[data-test="pay"]').text()).toBe('1,4');
    // Paid: nothing stays chosen for the next time.
    await wrapper.get('[data-test="pay"]').trigger('click');
    expect(wrapper.get('[data-test="pay"]').text()).toBe('');
});

it('offers nothing to choose without the right or a license (S-1754)', () => {
    const wrapper = page(false);
    expect(wrapper.find('[data-test="choose"]').exists()).toBe(false);
    expect(wrapper.find('[data-test="choose-all"]').exists()).toBe(false);
    expect(wrapper.find('[data-test="pay"]').exists()).toBe(false);
});
