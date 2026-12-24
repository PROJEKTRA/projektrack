// Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
// SPDX-License-Identifier: AGPL-3.0-only

import { mount, shallowMount } from '@vue/test-utils';
import { expect, it, vi } from 'vitest';
import ModuleTabs from '@/components/ModuleTabs.vue';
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
            counts: { all: 0, draft: 0, open: 0, overdue: 0, paid: 0 },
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
            counts: { all: 0, draft: 0, open: 0, overdue: 0, paid: 0 },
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

it('shows the status tabs with their numbers, and the other filters stay when one is chosen (S-1742)', () => {
    const page = shallowMount(Invoices, {
        props: {
            filters: { status: 'open', q: 'A-1' },
            invoices: { data: [], prev_page_url: null, next_page_url: null },
            open: true,
            counts: { all: 9, draft: 2, open: 4, overdue: 1, paid: 2 },
            companies: [],
            projects: [],
            from: '2026-11-01',
            to: '2026-11-30',
            canCreate: true,
            canDesign: false,
            reportsUrl: null,
            fromQuotes: false,
            today: '2026-12-21',
        } as never,
        global: { mocks: { $t: (key: string) => key } },
    });
    const tabs = page.findComponent(ModuleTabs);
    const items = tabs.props('items') as {
        key: string;
        text: string;
        href: { url: string };
    }[];
    const item = (key: string) => items.find((i) => i.key === key)!;

    expect(tabs.props('current')).toBe('open');
    expect(items.map((i) => i.key)).toEqual([
        'all',
        'draft',
        'open',
        'overdue',
        'paid',
    ]);
    expect(item('all').text).toBe('invoices:show_all (9)');
    expect(item('overdue').text).toBe('invoices:status.overdue (1)');
    expect(item('paid').href.url).toContain('status=paid');
    expect(item('paid').href.url).toContain('q=A-1');
    expect(item('all').href.url).not.toContain('status=');
    expect(item('all').href.url).toContain('q=A-1');
});

it('lists status, due day, number, customer, date and the amounts at the end of their cells (S-1742)', () => {
    const page = shallowMount(Invoices, {
        props: {
            filters: {},
            invoices: {
                data: [
                    {
                        id: 'i1',
                        number: 'INV-2026-0001',
                        company: 'Example',
                        status: 'open',
                        kind: 'invoice',
                        currency: 'EUR',
                        net_minor: 100,
                        gross_minor: 117,
                        open_minor: 117,
                        paid_minor: 0,
                        issue_date: '2026-12-01',
                        due_date: '2026-12-15',
                        overdue_days: 3,
                    },
                ],
                prev_page_url: null,
                next_page_url: null,
            },
            open: false,
            counts: { all: 1, draft: 0, open: 1, overdue: 1, paid: 0 },
            companies: [],
            projects: [],
            from: '2026-11-01',
            to: '2026-11-30',
            canCreate: false,
            canDesign: false,
            reportsUrl: null,
            fromQuotes: false,
            today: '2026-12-21',
        } as never,
        global: {
            mocks: { $t: (key: string) => key },
            stubs: {
                Badge: {
                    props: ['variant'],
                    template: '<span :data-variant="variant"><slot /></span>',
                },
            },
        },
    });

    expect(page.findAll('thead th').map((th) => th.text())).toEqual([
        'invoices:field.status',
        'invoices:field.due_date',
        'invoices:field.number',
        'invoices:field.company',
        'invoices:field.issue_date',
        'invoices:field.net',
        'invoices:field.open',
        'invoices:row_actions',
    ]);
    const cells = page.findAll('tbody td');
    expect(cells[5].classes()).toContain('text-end');
    expect(cells[6].classes()).toContain('text-end');
    // Overdue reads in words and stands out, not by colour alone.
    expect(cells[0].get('[data-variant]').attributes('data-variant')).toBe(
        'destructive',
    );
    expect(cells[1].text()).toContain('invoices:overdue');
});

it('has PDF and send at the end of a row of an issued invoice only (S-1742)', () => {
    const row = (id: string, status: string, number: string | null) => ({
        id,
        number,
        company: 'Example',
        status,
        kind: 'invoice',
        currency: 'EUR',
        net_minor: 100,
        gross_minor: 117,
        open_minor: 0,
        paid_minor: 0,
        issue_date: null,
        due_date: null,
        overdue_days: 0,
    });
    const page = shallowMount(Invoices, {
        props: {
            filters: {},
            invoices: {
                data: [
                    row('i1', 'open', 'INV-2026-0001'),
                    row('i2', 'draft', null),
                ],
                prev_page_url: null,
                next_page_url: null,
            },
            open: false,
            counts: { all: 2, draft: 1, open: 1, overdue: 0, paid: 0 },
            companies: [],
            projects: [],
            from: '2026-11-01',
            to: '2026-11-30',
            canCreate: false,
            canDesign: false,
            canSend: true,
            reportsUrl: null,
            fromQuotes: false,
            today: '2026-12-21',
        } as never,
        global: {
            mocks: { $t: (key: string) => key },
            stubs: {
                Button: { template: '<div><slot /></div>' },
                Link: {
                    props: ['href'],
                    template: '<a :href="href.url ?? href"><slot /></a>',
                },
            },
        },
    });

    expect(page.find('[data-test="row-pdf-i1"]').attributes('href')).toContain(
        '/invoices/i1/pdf',
    );
    expect(page.find('[data-test="row-send-i1"]').exists()).toBe(true);
    expect(page.find('[data-test="row-pdf-i2"]').exists()).toBe(false);
    expect(page.find('[data-test="row-send-i2"]').exists()).toBe(false);
});
