// Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
// SPDX-License-Identifier: AGPL-3.0-only

import { shallowMount } from '@vue/test-utils';
import { expect, it, vi } from 'vitest';
import EmptyState from '@/components/EmptyState.vue';
import History from './History.vue';

const get = vi.hoisted(() => vi.fn());
vi.mock('@inertiajs/vue3', () => ({
    Head: { render: () => null },
    Link: { props: ['href'], template: '<a :href="href"><slot /></a>' },
    router: { get },
}));
vi.mock('@/i18n/strings', () => ({ t: (key: string) => key }));
vi.mock('@/i18n/formats', () => ({
    formatDay: (day: string) => day,
    formatMoney: (minor: number, currency: string) => `${minor} ${currency}`,
}));

const event = {
    day: '2026-12-04',
    kind: 'invoices',
    text: 'invoices:client_event.invoice',
    args: { number: 'INV-1' },
    href: '/invoices/1',
    file: false,
    amount_minor: 100,
    currency: 'BAM',
};
const page = (history: object, kind: string | null = null) =>
    shallowMount(History, {
        props: {
            company: { id: 'c1', name: 'Muster' },
            history: {
                data: [event],
                page: 1,
                pages: 1,
                kinds: ['invoices'],
                years: ['2026'],
                ...history,
            },
            kind,
            year: null,
        },
        global: { mocks: { $t: (key: string) => key } },
    });

it('keeps the choice in the address and drops the page', async () => {
    const shown = page({ page: 2, pages: 3 }, 'invoices');
    const select = shown.get('[data-test="history-year"]');
    await select.setValue('2026');
    expect(get.mock.calls[0]?.[0]).toBe(
        '/crm/companies/c1/history?kind=invoices&year=2026',
    );
});

it('tells an empty history from a choice that finds nothing', () => {
    const title = (kind: string | null) =>
        page({ data: [] }, kind).getComponent(EmptyState).props('title');
    expect(title(null)).toBe('crm:history.empty');
    expect(title('quotes')).toBe('crm:history.none_found');
});
