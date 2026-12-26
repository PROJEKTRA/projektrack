/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { mount } from '@vue/test-utils';
import type { VueWrapper } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import DashboardResult from './DashboardResult.vue';
import type { PeriodResult } from '@/lib/chart';

// Stand-ins for Inertia and the string and format helpers, not parts of the app.
vi.mock('@inertiajs/vue3', async () => {
    const { defineComponent, h } = await import('vue');

    return {
        Link: defineComponent({
            props: { href: { type: String, default: '' } },
            setup:
                (props, { slots }) =>
                () =>
                    h('a', { href: props.href }, slots.default?.()),
        }),
    };
});
vi.mock('@/i18n/strings', () => ({ t: (id: string) => id }));
vi.mock('@/i18n/formats', () => ({
    formatMoney: (minor: number, currency: string) => `${minor} ${currency}`,
    formatMonth: (month: string) => `month ${month}`,
    formatsLocale: () => 'en',
}));

let wrapper: VueWrapper | null = null;

afterEach(() => {
    wrapper?.unmount();
    wrapper = null;
});

function card(more: Partial<PeriodResult> = {}): VueWrapper {
    wrapper = mount(DashboardResult, {
        props: {
            result: {
                currency: 'EUR',
                labels: ['2026-10', '2026-11', '2026-12'],
                income: [10000, 0, 5000],
                expense: [2000, 3000, 0],
                totals: { income: 15000, expense: 5000, result: 10000 },
                partial: false,
                converted: false,
                links: [
                    { label: 'write', href: '/invoices?new=1' },
                    { label: 'enter', href: '/expenses?new=1' },
                ],
                ...more,
            },
        },
        global: { mocks: { $t: (id: string) => id } },
    });

    return wrapper;
}

describe('result of the period', () => {
    it('shows income, expense and result, and a bar pair per month', () => {
        const w = card();

        expect(w.get('[data-test="result-income"]').text()).toBe('15000 EUR');
        expect(w.get('[data-test="result-expense"]').text()).toBe('5000 EUR');
        expect(w.get('[data-test="result-result"]').text()).toBe('10000 EUR');
        const months = w.findAll('[data-test="result-month"]');
        expect(months).toHaveLength(3);
        expect(months[0]!.findAll('[data-bar]')).toHaveLength(2);
        expect(months[0]!.attributes('aria-label')).toBe(
            'month 2026-10: core:dashboard.result_income 10000 EUR, core:dashboard.result_expense 2000 EUR, core:dashboard.result_result 8000 EUR',
        );
        expect(w.find('[data-test="result-empty"]').exists()).toBe(false);
        expect(w.text()).not.toContain('core:dashboard.result_other');
    });

    it('offers the same values as a table, with the result per month', async () => {
        const w = card();

        await w.get('[data-test="result-table-toggle"]').trigger('click');
        const rows = w.findAll('[data-test="result-table"] tbody tr');
        expect(rows).toHaveLength(3);
        expect(rows[1]!.findAll('td').map((c) => c.text())).toEqual([
            '0 EUR',
            '3000 EUR',
            '-3000 EUR',
        ]);
        expect(w.find('[data-test="result-month"]').exists()).toBe(false);
    });

    it('says that data is needed, with the two ways to fill it', () => {
        const w = card({
            income: [0, 0, 0],
            expense: [0, 0, 0],
            totals: { income: 0, expense: 0, result: 0 },
        });

        const empty = w.get('[data-test="result-empty"]');
        expect(empty.text()).toContain('core:dashboard.result_empty');
        expect(empty.findAll('a').map((a) => a.attributes('href'))).toEqual([
            '/invoices?new=1',
            '/expenses?new=1',
        ]);
        expect(w.find('[data-test="result-month"]').exists()).toBe(false);
        expect(w.find('[data-test="result-table-toggle"]').exists()).toBe(
            false,
        );
    });

    it('says so when amounts in other currencies are left out', () => {
        expect(card({ partial: true }).text()).toContain(
            'core:dashboard.result_other',
        );
    });

    it('says that converted amounts are in it, and that others are not (S-1833)', () => {
        expect(card().text()).not.toContain('result_converted');
        const some = card({ converted: true }).text();
        expect(some).toContain('core:dashboard.result_converted');
        expect(some).not.toContain('result_other');
        expect(card({ converted: true, partial: true }).text()).toContain(
            'core:dashboard.result_other_rest',
        );
    });
});
