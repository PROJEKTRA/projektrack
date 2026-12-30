/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */
import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import words from '../../../lang/en/controlling.json';
import Revenue from './Revenue.vue';

vi.mock('@inertiajs/vue3', () => ({
    Head: { template: '<i />' },
    Link: { props: ['href'], template: '<a :href="href"><slot /></a>' },
    router: { get: vi.fn() },
    usePage: () => ({ props: { errors: {} } }),
}));
const text = (id: string, values?: Record<string, unknown>) =>
    values ? `${id} ${Object.values(values).join(' ')}` : id;
vi.mock('@/i18n/strings', () => ({
    t: (id: string, values?: Record<string, unknown>) =>
        values ? `${id} ${Object.values(values).join(' ')}` : id,
}));

const cell = {
    currency: 'BAM',
    invoiced_minor: 700000,
    expenses_minor: 0,
    open_minor: 300000,
    open_minutes: 1800,
    draft_minutes: 0,
    without_rate_minutes: 0,
    agreed_minutes: 0,
    submitted_minor: 50000,
    submitted_minutes: 300,
    submitted_without_rate_minutes: 0,
    submitted_agreed_minutes: 0,
};
const total = {
    currency: 'BAM',
    invoiced_minor: 700000,
    expenses_minor: 0,
    open_minor: 300000,
    submitted_minor: 50000,
    converted: false,
    missing: [] as string[],
    rates: [] as { currency: string; rate: string; date: string | null }[],
};
const page = (
    revenue: Record<string, unknown> = {},
    more: Record<string, unknown> = {},
) =>
    mount(Revenue, {
        props: {
            revenue: {
                from: '2027-01',
                to: '2027-03',
                by: 'customer' as const,
                whole: true,
                earlier_minutes: 0,
                rows: [{ id: 'c1', name: 'Demo d.o.o.', ...cell }],
                sums: [cell],
                total,
                ...revenue,
            },
            only: { customer: null, project: null },
            canInvoice: false,
            ...more,
        },
        global: { mocks: { $t: text }, stubs: { RevenueTabs: true } },
    });

describe('revenue', () => {
    it('leads from a customer to its projects and shows no second sum for one currency', () => {
        const one = page();
        const href = one.get('[data-test="row"] a').attributes('href');
        expect(href).toContain('by=project');
        expect(href).toContain('customer_id=c1');
        expect(one.get('[data-test="row"]').text()).toContain(
            'controlling:revenue.hours 30:00',
        );
        expect(one.find('[data-test="total"]').exists()).toBe(false);
        expect(one.find('[data-test="write"]').exists()).toBe(false);
    });

    it('names hours on a draft, without a rate and on an agreed price', () => {
        const row = {
            ...cell,
            draft_minutes: 60,
            without_rate_minutes: 120,
            agreed_minutes: 180,
        };
        const said = page({ rows: [{ id: null, name: null, ...row }] })
            .get('[data-test="row"]')
            .text();
        expect(said).toContain('controlling:revenue.no_project');
        expect(said).toContain('controlling:revenue.draft 1:00');
        expect(said).toContain('controlling:revenue.without_rate 2:00');
        expect(said).toContain('controlling:revenue.agreed 3:00');
    });

    it('says which currency has no rate instead of a wrong sum', () => {
        const two = page({
            sums: [cell, { ...cell, currency: 'EUR' }],
            total: { ...total, open_minor: null, missing: ['EUR'] },
        });
        expect(two.get('[data-test="missing"]').text()).toContain('EUR');
        expect(two.get('[data-test="total"]').text()).toContain('-');
    });

    it('shows the hours of a project in its own currency, and expenses and rates in the sum of all', () => {
        const mixed = page(
            {
                sums: [cell, { ...cell, currency: 'EUR' }],
                total: {
                    ...total,
                    expenses_minor: 20000,
                    converted: true,
                    rates: [{ currency: 'EUR', rate: '1.95583', date: null }],
                },
                packages: [
                    { ...cell, id: 'w', name: 'Build', currency: 'EUR' },
                ],
            },
            { only: { customer: null, project: { id: 'p', name: 'Shop' } } },
        );
        const packages = mixed.get('[data-test="packages"]').text();
        expect(packages).toContain('EUR');
        expect(packages).not.toContain('BAM');
        expect(mixed.get('[data-test="total"]').text()).toContain('200');
        expect(mixed.get('[data-test="rate"]').text()).toContain('1.95583');
    });

    it('says what is not in the table: older hours, and projects one may not see', () => {
        const some = page({ whole: false, earlier_minutes: 600 });
        expect(some.get('[data-test="earlier"]').text()).toContain('10:00');
        expect(some.find('[data-test="partial"]').exists()).toBe(true);
        expect(page().find('[data-test="partial"]').exists()).toBe(false);
        // Today and not the end of the period, hours only, twice for one written by hand.
        expect(words['revenue.how']).toContain('show today');
        expect(words['revenue.how']).toContain(
            'expenses still to be passed on',
        );
        expect(words['revenue.how']).toContain('two columns');
        expect(words['revenue.submitted']).toBe(
            'Handed in, not approved, about',
        );
    });

    it('says what will appear in a new company', () => {
        const none = page({ rows: [], sums: [] }, { canInvoice: true });
        expect(none.find('[data-test="revenue"]').exists()).toBe(false);
        expect(none.get('[data-test="empty"]').text()).toBe(
            'controlling:revenue.empty',
        );
        expect(none.find('[data-test="write"]').exists()).toBe(true);
    });
});
