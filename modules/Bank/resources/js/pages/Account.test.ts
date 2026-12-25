// Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
// SPDX-License-Identifier: AGPL-3.0-only

import { flushPromises, mount } from '@vue/test-utils';
import { expect, it, vi } from 'vitest';
import { ref } from 'vue';
import Account from './Account.vue';
import { formatDay } from '@/i18n/formats';

const shared = vi.hoisted(() => ({
    errors: {} as Record<string, string>,
    // What Inertia keeps with the history entry, by its key.
    kept: new Map<string, unknown>(),
}));
vi.mock('@inertiajs/vue3', async () => ({
    ...(await vi.importActual<Record<string, unknown>>('@inertiajs/vue3')),
    Head: { render: () => null },
    usePage: () => ({ props: { errors: shared.errors } }),
    useRemember: (data: unknown, key: string) => {
        if (!shared.kept.has(key)) {
            // A plain object comes back as a ref, as Inertia gives it.
            shared.kept.set(key, ref(data));
        }

        return shared.kept.get(key);
    },
}));
vi.mock('@/i18n/strings', () => ({ t: (key: string) => key }));

const page = (csvMapping: Record<string, string | number | boolean> | null) =>
    mount(Account, {
        props: {
            account: {
                id: 'a',
                name: 'Main',
                currency: 'EUR',
                iban: '••••3000',
            },
            statements: [],
            transactions: [],
            proposals: [],
            transfer: null,
            csvMapping,
            can: { import: true, match: false },
        },
        global: { mocks: { $t: (key: string) => key } },
    });

async function choose(
    wrapper: ReturnType<typeof page>,
    name: string,
    text: string,
) {
    const file = new File(['x'], name);
    file.slice = () => ({ text: async () => text }) as Blob;
    const input = wrapper.get('[data-test="statement-input"]');
    Object.defineProperty(input.element, 'files', { value: [file] });
    await input.trigger('change');
    await flushPromises();
}

it('offers the columns of a CSV file before anything is sent, from its first lines (S-1727)', async () => {
    const wrapper = page(null);
    expect(wrapper.find('[data-test="csv-panel"]').exists()).toBe(false);

    await choose(
        wrapper,
        'export.csv',
        'Datum;Betrag;Zweck\n03.11.2026;1.234,56;Rent\n',
    );

    const panel = wrapper.get('[data-test="csv-panel"]');
    expect(panel.text()).toContain('1: Datum');
    expect(panel.text()).toContain('3: Zweck');
    expect(panel.text()).toContain('03.11.2026');
    expect(panel.findAll('select').length).toBeGreaterThanOrEqual(8);
});

it('takes the remembered columns as the start of the choice', async () => {
    const wrapper = page({
        date: 2,
        amount: 0,
        debit: '',
        credit: '',
        reference: 1,
        counterparty: '',
        date_format: 'Y-m-d',
        decimal: '.',
        header: false,
    });
    await choose(wrapper, 'export.csv', 'a,b,c\n1,2,3\n');

    const selects = wrapper.get('[data-test="csv-panel"]').findAll('select');
    expect((selects[0].element as HTMLSelectElement).value).toBe('2');
    expect((selects[1].element as HTMLSelectElement).value).toBe('0');
    expect((selects[6].element as HTMLSelectElement).value).toBe('Y-m-d');
});

it('offers the transfer file only with somebody ticked, and says why the server refused one (review)', async () => {
    shared.errors = { execution_date: 'No past day' };
    const wrapper = mount(Account, {
        props: {
            account: {
                id: 'a',
                name: 'Main',
                currency: 'EUR',
                iban: '••••3000',
            },
            statements: [],
            transactions: [],
            proposals: [],
            transfer: {
                sepa: true,
                ready: [
                    {
                        user_id: 'u1',
                        name: 'Anna',
                        amount: '1.00',
                        amount_minor: 100,
                        count: 1,
                        changed: false,
                    },
                ],
                missing: [],
            },
            csvMapping: null,
            can: { import: true, match: false },
        },
        global: { mocks: { $t: (key: string) => key } },
    });

    expect(wrapper.find('a[data-test="transfer-go"]').exists()).toBe(false);
    await wrapper.get('input[type="checkbox"]').setValue(true);
    expect(wrapper.find('a[data-test="transfer-go"]').exists()).toBe(true);
    expect(wrapper.text()).toContain('No past day');
    // Nor without a day (L6).
    await wrapper.get('[data-test="pay-day"]').setValue('');
    expect(wrapper.find('a[data-test="transfer-go"]').exists()).toBe(false);
});

it('offers a proposed payout for confirmation and the way back once it is booked (S-1728)', () => {
    const row = {
        booked_on: '2026-11-05',
        amount: '-40.00',
        amount_minor: -4000,
        negative: true,
        currency: 'EUR',
        counterparty: 'Anna',
        reference: null,
        matches: [],
        returned: false,
        unverified: false,
    };
    const wrapper = mount(Account, {
        props: {
            account: {
                id: 'a',
                name: 'Main',
                currency: 'EUR',
                iban: '••••3000',
            },
            statements: [],
            transactions: [
                { ...row, id: 't1', status: 'open', payout: null },
                {
                    ...row,
                    id: 't2',
                    status: 'matched',
                    payout: { amount_minor: 4000, count: 1 },
                },
            ],
            proposals: [],
            payouts: [
                {
                    transaction_id: 't1',
                    name: 'Anna',
                    rank: 'amount',
                    amount_minor: 4000,
                    count: 1,
                    expense_ids: ['e1'],
                },
            ],
            transfer: null,
            csvMapping: null,
            can: { import: false, match: false, payout: true },
        },
        global: { mocks: { $t: (key: string) => key } },
    });

    const proposed = wrapper.get('[data-test="payout"]').text();
    expect(proposed).toContain('Anna');
    expect(proposed).toContain('bank:payout.rank.amount');
    expect(proposed).toContain('bank:matching.check');
    expect(wrapper.findAll('[data-test="confirm-payout"]')).toHaveLength(1);
    expect(wrapper.findAll('[data-test="undo-payout"]')).toHaveLength(1);
    // Without the right to match invoices nothing of that side is offered.
    expect(wrapper.find('[data-test="ignore-transaction"]').exists()).toBe(
        false,
    );
});

it('shows the clear proposals and their total before they are booked together, and offers to remember a payer (S-1728)', async () => {
    const proposal = {
        customer: 'Customer',
        counterparty: 'Payer',
        rank: 'clear',
        amount: '1.00',
        open: '1.00',
        open_minor: 100,
        together: true,
    };
    const transaction = {
        id: 't1',
        booked_on: '2026-11-05',
        amount: '1.00',
        amount_minor: 100,
        negative: false,
        currency: 'EUR',
        counterparty: 'Payer',
        reference: null,
        status: 'open',
        matches: [],
        returned: false,
        unverified: false,
        remembered: true,
    };
    const second = {
        ...transaction,
        id: 't2',
        booked_on: '2026-11-06',
        reference: 'Payment INV-2',
        unverified: true,
        remembered: false,
    };
    const wrapper = mount(Account, {
        props: {
            account: {
                id: 'a',
                name: 'Main',
                currency: 'EUR',
                iban: '••••3000',
            },
            statements: [],
            transactions: [transaction, second],
            proposals: [
                {
                    ...proposal,
                    transaction_id: 't1',
                    invoice_id: 'i1',
                    number: 'INV-1',
                    amount_minor: 11900,
                    can_remember: true,
                },
                {
                    ...proposal,
                    transaction_id: 't2',
                    invoice_id: 'i2',
                    number: 'INV-2',
                    amount_minor: 100,
                    booked_on: '2026-11-06',
                    reference: 'Payment INV-2',
                    unverified: true,
                },
                {
                    ...proposal,
                    transaction_id: 't3',
                    invoice_id: 'i3',
                    number: 'INV-3',
                    amount_minor: 5000,
                    rank: 'rule',
                    together: false,
                },
            ],
            transfer: null,
            csvMapping: null,
            can: { import: false, match: true },
        },
        global: { mocks: { $t: (key: string) => key } },
    });

    // Nothing can be booked together before the list is on the screen.
    expect(wrapper.find('[data-test="clear-go"]').exists()).toBe(false);
    await wrapper.get('[data-test="clear-open"]').trigger('click');

    const rows = wrapper.findAll('[data-test="clear-row"]');
    expect(rows).toHaveLength(2);
    expect(rows[0].text()).toContain('INV-1');
    expect(wrapper.get('[data-test="clear-total"]').text()).toContain('120');
    expect(wrapper.find('[data-test="clear-go"]').exists()).toBe(true);
    expect(wrapper.findAll('[data-test="remember"]')).toHaveLength(1);
    expect(wrapper.find('[data-test="forget-payer"]').exists()).toBe(true);
    // Booking day and reference are read before booking; a payment from a CSV file says it is unverified.
    expect(rows[1].text()).toContain(formatDay('2026-11-06'));
    expect(rows[1].text()).toContain('Payment INV-2');
    expect(rows[1].text()).toContain('bank:transactions.unverified');
    // A remembered payer can be forgotten also after everything of it is booked.
    await wrapper.setProps({
        transactions: [{ ...transaction, status: 'matched' }],
    });
    expect(wrapper.find('[data-test="forget-payer"]').exists()).toBe(true);
});

it('offers the split by hand only for a payment received that is not fully matched (S-1728)', () => {
    const row = {
        booked_on: '2026-11-05',
        amount: '1.00',
        amount_minor: 100,
        negative: false,
        currency: 'EUR',
        counterparty: 'Payer',
        reference: null,
        status: 'open',
        matches: [],
        returned: false,
        unverified: false,
    };
    const offered = (match: boolean) =>
        mount(Account, {
            props: {
                account: {
                    id: 'a',
                    name: 'Main',
                    currency: 'EUR',
                    iban: '••••3000',
                },
                statements: [],
                transactions: [
                    { ...row, id: 't1' },
                    { ...row, id: 't2', status: 'partial' },
                    { ...row, id: 't3', status: 'matched' },
                    { ...row, id: 't4', negative: true, amount_minor: -100 },
                    { ...row, id: 't5', returned: true },
                    { ...row, id: 't6', reversal: true },
                ],
                proposals: [],
                transfer: null,
                csvMapping: null,
                can: { import: false, match },
            },
            global: { mocks: { $t: (key: string) => key } },
        }).findAll('[data-test="split-open"]').length;

    expect(offered(true)).toBe(2);
    expect(offered(false)).toBe(0);
});

it('warns about a person whose open expenses are in an earlier transfer file, and still offers the file (S-1730)', async () => {
    shared.errors = {};
    const person = { amount: '1.00', amount_minor: 100, count: 1 };
    const wrapper = mount(Account, {
        props: {
            account: { id: 'a', name: 'Main', currency: 'EUR', iban: null },
            statements: [],
            transactions: [],
            proposals: [],
            transfer: {
                sepa: true,
                ready: [
                    {
                        ...person,
                        user_id: 'u1',
                        name: 'Anna',
                        changed: false,
                        filed_on: '2026-11-20',
                    },
                    {
                        ...person,
                        user_id: 'u2',
                        name: 'Ben',
                        changed: false,
                        filed_on: null,
                    },
                ],
                missing: [],
            },
            csvMapping: null,
            can: { import: true, match: false },
        },
        global: { mocks: { $t: (key: string) => key } },
    });
    const tick = (id: string) =>
        wrapper.get(`[data-test="pay-${id}"]`).setValue(true);
    const warning = () => wrapper.find('[data-test="filed-warning"]');

    expect(wrapper.find('[data-test="filed-u1"]').exists()).toBe(true);
    expect(wrapper.find('[data-test="filed-u2"]').exists()).toBe(false);
    await tick('u2');
    expect(warning().exists()).toBe(false);
    expect(
        wrapper.get('a[data-test="transfer-go"]').attributes('href'),
    ).not.toContain('again');
    await tick('u1');
    expect(warning().exists()).toBe(true);
    expect(wrapper.find('a[data-test="transfer-go"]').exists()).toBe(true);

    // The download leaves the page as it is, so the page itself remembers what was asked for.
    const link = wrapper.get('a[data-test="transfer-go"]');
    link.element.addEventListener('click', (e) => e.preventDefault());
    await link.trigger('click');
    expect(wrapper.find('[data-test="filed-u2"]').exists()).toBe(true);
    // The server makes a second file only for who was shown the warning.
    expect(link.attributes('href')).toContain('again=1');
    // Kept with the history entry: the way back brings the page up again with its old props.
    expect(shared.kept.has('transfer-asked:a')).toBe(true);
});

it('shows the rate, the booking day and both amounts of a proposal between BAM and EUR (S-1728)', () => {
    const wrapper = mount(Account, {
        props: {
            account: { id: 'a', name: 'Marks', currency: 'BAM', iban: null },
            statements: [],
            transactions: [
                {
                    id: 't1',
                    booked_on: '2026-11-05',
                    amount: '232.74',
                    amount_minor: 23274,
                    negative: false,
                    currency: 'BAM',
                    counterparty: 'Payer',
                    reference: 'INV-1',
                    status: 'open',
                    matches: [],
                    returned: false,
                    unverified: false,
                },
            ],
            proposals: [
                {
                    transaction_id: 't1',
                    invoice_id: 'i1',
                    number: 'INV-1',
                    customer: 'Alpha',
                    counterparty: 'Payer',
                    rank: 'clear',
                    amount: '232.74',
                    amount_minor: 23274,
                    open: '119.00',
                    open_minor: 11900,
                    currency: 'EUR',
                    invoice_amount_minor: 11900,
                    rate: '1.95583',
                    booked_on: '2026-11-05',
                },
            ],
            transfer: null,
            csvMapping: null,
            can: { import: false, match: true },
        },
        global: {
            mocks: {
                $t: (key: string, values?: Record<string, unknown>) =>
                    `${key} ${Object.values(values ?? {}).join(' ')}`,
            },
        },
    });

    const proposal = wrapper.get('[data-test="proposal"]').text();
    // What is booked on the invoice, in euro, and what of the payment it takes, in marks.
    expect(proposal).toMatch(/EUR\s119\.00/);
    expect(proposal).toContain('232.74');
    expect(proposal).toContain('bank:matching.converted');
    expect(proposal).toContain('1.95583');
    expect(proposal).toContain(formatDay('2026-11-05'));
});

it('offers the supplier invoice a payment names, and the way back once it is paid (S-1749)', () => {
    const row = {
        booked_on: '2026-11-05',
        amount: '-100.00',
        amount_minor: -10000,
        negative: true,
        currency: 'BAM',
        counterparty: 'Papir',
        reference: 'R-17',
        matches: [],
        returned: false,
        unverified: false,
    };
    const wrapper = mount(Account, {
        props: {
            account: { id: 'a', name: 'Main', currency: 'BAM', iban: null },
            statements: [],
            transactions: [
                { ...row, id: 't1', status: 'open' },
                {
                    ...row,
                    id: 't2',
                    status: 'matched',
                    supplier: { amount_minor: 10000 },
                    returned: true,
                },
            ],
            proposals: [],
            supplierPayouts: [
                {
                    transaction_id: 't1',
                    invoice_id: 'i1',
                    number: 'R-17',
                    supplier: 'Papir d.o.o.',
                    amount_minor: 10000,
                },
            ],
            transfer: null,
            csvMapping: null,
            can: { import: false, match: false, supplier: true },
        },
        global: { mocks: { $t: (key: string) => key } },
    });

    const proposed = wrapper.findAll('[data-test="bill"]');
    expect(proposed).toHaveLength(1);
    expect(proposed[0].text()).toContain('R-17');
    expect(proposed[0].text()).toContain('Papir d.o.o.');
    expect(wrapper.findAll('[data-test="confirm-bill"]')).toHaveLength(1);
    expect(wrapper.findAll('[data-test="undo-bill"]')).toHaveLength(1);
    // The bank took the money back: it is the invoice that needs a look.
    expect(wrapper.get('[data-test="returned"]').text()).toBe(
        'bank:supplier.returned_warning',
    );
});
