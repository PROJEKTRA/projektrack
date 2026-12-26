// Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
// SPDX-License-Identifier: AGPL-3.0-only

import { mount } from '@vue/test-utils';
import { expect, it, vi } from 'vitest';
import Cash from './Cash.vue';

vi.mock('@inertiajs/vue3', async () => ({
    ...(await vi.importActual<Record<string, unknown>>('@inertiajs/vue3')),
    Head: { render: () => null },
    Link: { template: '<a><slot /></a>' },
}));
vi.mock('@/i18n/strings', () => ({ t: (key: string) => key }));

const entry = (number: string, amount: number, more = {}) => ({
    id: number,
    number,
    day: '2026-11-02',
    amount_minor: amount,
    balance_minor: 1000,
    description: 'Paper',
    reference: null,
    reverses: null,
    reason: null,
    reversed: false,
    correctable: true,
    ...more,
});

const page = (
    can: { write: boolean; seal: boolean },
    sealed = false,
    entries = [
        entry('CB-2026-0001', 1000),
        entry('CB-2026-0002', -250, { correctable: false, reversed: true }),
    ],
) =>
    mount(Cash, {
        props: {
            report: {
                month: '2026-11',
                currency: 'EUR',
                opening_minor: 0,
                closing_minor: 750,
                entries,
                sealed,
                hash: sealed ? 'abc' : null,
            },
            balance: 750,
            months: ['2026-12', '2026-11'],
            today: '2026-12-23',
            can,
        },
        global: {
            mocks: { $t: (key: string) => key },
            stubs: {
                FormDialog: {
                    props: ['open'],
                    template: '<div v-if="open"><slot /></div>',
                },
            },
        },
    });

it('shows opening, each entry with its balance and closing, money in and out apart (S-1733)', () => {
    const wrapper = page({ write: true, seal: true });
    const cells = wrapper.get('[data-test="entry-CB-2026-0002"]').findAll('td');

    expect(cells[3]?.text()).toBe('');
    expect(cells[4]?.text()).toContain('2.50');
    expect(cells[5]?.text()).toContain('10.00');
    expect(wrapper.get('[data-test="closing"]').text()).toContain('7.50');
    expect(wrapper.find('[data-test="correct-CB-2026-0001"]').exists()).toBe(
        true,
    );
    expect(wrapper.find('[data-test="correct-CB-2026-0002"]').exists()).toBe(
        false,
    );
    expect(
        wrapper.get('[data-test="export-csv"]').attributes('href'),
    ).toContain('month=2026-11&format=csv');
});

it('offers no writing to a person who may only read', () => {
    const wrapper = page({ write: false, seal: false });

    expect(wrapper.find('[data-test="new-entry"]').exists()).toBe(false);
    expect(wrapper.find('[data-test="seal"]').exists()).toBe(false);
});

it('proposes the entry itself for the correction, dated today when its month is sealed', async () => {
    const value = (wrapper: ReturnType<typeof page>, name: string) =>
        (wrapper.get(`input[name="${name}"]`).element as HTMLInputElement)
            .value;
    const day = (wrapper: ReturnType<typeof page>) =>
        wrapper.get<HTMLInputElement>('input[name="day"]').element.dataset.day;

    const open = page({ write: true, seal: true });
    await open.get('[data-test="correct-CB-2026-0001"]').trigger('click');
    expect(day(open)).toBe('2026-11-02');
    expect(value(open, 'amount')).toBe('10.00');

    const sealed = page({ write: true, seal: false }, true);
    await sealed.get('[data-test="correct-CB-2026-0001"]').trigger('click');
    expect(day(sealed)).toBe('2026-12-23');

    await sealed.get('[data-test="with-new"]').setValue(false);
    expect(sealed.find('input[name="amount"]').exists()).toBe(false);
});
