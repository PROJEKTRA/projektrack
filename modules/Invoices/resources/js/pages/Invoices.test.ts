// Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
// SPDX-License-Identifier: AGPL-3.0-only

import { mount, shallowMount } from '@vue/test-utils';
import { expect, it, vi } from 'vitest';
import { Button } from '@/components/ui/button';
import Invoices from './Invoices.vue';

vi.mock('@/i18n/strings', () => ({ t: (key: string) => key }));
vi.mock('@/i18n/formats', () => ({
    formatDay: (v: string) => v,
    formatMoney: (v: number) => String(v),
}));
vi.mock('@/lib/rateClasses', () => ({ rateClasses: () => [] }));
vi.mock('@inertiajs/vue3', async (load) => ({
    ...(await load<object>()),
    router: { reload: vi.fn() },
}));

const tests = (canCreate: boolean, canDesign: boolean) =>
    shallowMount(Invoices, {
        props: {
            filters: {},
            invoices: { data: [], prev_page_url: null, next_page_url: null },
            open: false,
            companies: [],
            projects: [],
            from: '2026-12-01',
            to: '2026-12-31',
            canCreate,
            canDesign,
            reportsUrl: null,
            fromQuotes: false,
            today: '2026-12-21',
        } as never,
        global: {
            mocks: { $t: (key: string) => key },
            stubs: {
                DropdownMenu: { template: '<div><slot /></div>' },
                DropdownMenuTrigger: { template: '<div><slot /></div>' },
            },
        },
    })
        .findAllComponents(Button)
        .map((b) => b.attributes('data-test'));

it('keeps the quiet links in a menu on a phone, and no empty menu without them', () => {
    expect(tests(true, true)).toContain('invoice-more');
    expect(tests(false, true)).toContain('invoice-more');
    expect(tests(false, false)).not.toContain('invoice-more');
});

const kinds = (props: Record<string, unknown>) =>
    mount(Invoices, {
        shallow: true,
        props: {
            filters: {},
            invoices: { data: [], prev_page_url: null, next_page_url: null },
            open: false,
            companies: [],
            projects: [],
            from: '2026-11-01',
            to: '2026-11-30',
            canCreate: true,
            canDesign: false,
            reportsUrl: null,
            fromQuotes: false,
            today: '2026-12-21',
            ...props,
        } as never,
        global: {
            mocks: { $t: (key: string) => key },
            stubs: {
                FormDialog: {
                    props: ['save'],
                    template: '<div :data-save="save"><slot /></div>',
                },
                Button: { template: '<button><slot /></button>' },
                Link: { template: '<a><slot /></a>' },
            },
        },
    });

it('offers one button and in the dialog only the kinds this person may use (S-1717)', async () => {
    const page = kinds({});
    expect(page.findAll('[data-test="new-invoice"]')).toHaveLength(1);
    expect(page.find('[data-test="kind-free"]').exists()).toBe(true);
    expect(page.find('[data-test="kind-recurring"]').exists()).toBe(true);
    expect(page.find('[data-test="kind-report"]').exists()).toBe(false);
    expect(page.find('[data-test="kind-quote"]').exists()).toBe(false);
    const all = kinds({ reportsUrl: '/service-reports', fromQuotes: true });
    expect(all.find('[data-test="kind-report"]').exists()).toBe(true);
    expect(all.find('[data-test="kind-quote"]').exists()).toBe(true);
    // Nothing to create until a kind is chosen.
    expect(all.find('[data-save]').attributes('data-save')).toBe('');
    await all.find('[data-test="kind-time"]').trigger('click');
    expect(all.find('[data-save]').attributes('data-save')).toBe(
        'invoices:create',
    );
});

it('says when no accepted quote waits (S-1718)', async () => {
    const page = kinds({ fromQuotes: true, quotes: [] });
    await page.find('[data-test="kind-quote"]').trigger('click');
    expect(page.find('[data-test="no-quotes"]').exists()).toBe(true);
});

it('has no button for who may not create invoices (S-1717)', () => {
    const page = kinds({ canCreate: false });
    expect(page.find('[data-test="new-invoice"]').exists()).toBe(false);
});

it('offers no create while no quote can be chosen (S-1718)', async () => {
    const save = async (props: Record<string, unknown>) => {
        const page = kinds({ fromQuotes: true, ...props });
        await page.find('[data-test="kind-quote"]').trigger('click');
        return page.find('[data-save]').attributes('data-save');
    };
    expect(await save({})).toBe('');
    expect(await save({ quotes: [] })).toBe('');
    const row = { id: '1', number: 'Q-1', company: 'C', title: 'T' };
    expect(
        await save({
            quotes: [{ ...row, net_minor: 1, currency: 'BAM', url: '/x' }],
        }),
    ).toBe('invoices:create');
});
