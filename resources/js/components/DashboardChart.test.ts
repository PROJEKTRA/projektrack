/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { mount } from '@vue/test-utils';
import type { VueWrapper } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import DashboardChart from './DashboardChart.vue';
import type { Chart } from '@/lib/chart';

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
    formatDay: (date: string) => `day ${date}`,
    formatMoney: (minor: number, currency: string) => `${minor} ${currency}`,
    formatMonth: (month: string) => `month ${month}`,
    formatsLocale: () => 'en',
}));

let wrapper: VueWrapper | null = null;

afterEach(() => {
    wrapper?.unmount();
    wrapper = null;
});

function chart(more: Partial<Chart> = {}): VueWrapper {
    wrapper = mount(DashboardChart, {
        props: {
            chart: {
                key: 'timesheets.weeks',
                title: 'timesheets:dashboard.chart_own',
                unit: 'minutes',
                labels: ['2026-11-23', '2026-11-30', '2026-12-07'],
                series: [
                    { label: 'billable', values: [120, 0, 225] },
                    { label: 'other', values: [30, 0, 0] },
                ],
                ...more,
            },
        },
        global: { mocks: { $t: (id: string) => id } },
    });

    return wrapper;
}

describe('dashboard chart', () => {
    it('stacks the series per column and leaves an empty week empty', () => {
        const columns = chart().findAll('svg g[tabindex="0"]');

        expect(columns).toHaveLength(3);
        expect(columns[0]!.findAll('path')).toHaveLength(2);
        expect(columns[1]!.findAll('path')).toHaveLength(0);
        expect(columns[2]!.findAll('path')).toHaveLength(1);
        expect(columns[0]!.attributes('aria-label')).toBe(
            'day 2026-11-23: billable 2:00, other 0:30',
        );
    });

    it('shows a legend for two series and the values on hover', async () => {
        const w = chart();

        expect(w.text()).toContain('billable');
        await w.findAll('svg g[tabindex="0"]')[0]!.trigger('mouseenter');
        const tip = w.get('[data-test="chart-tooltip"]');
        expect(tip.text()).toContain('2:00');
        expect(tip.text()).toContain('core:dashboard.chart_total');
        expect(tip.text()).toContain('2:30');
    });

    it('offers the same numbers as a table', async () => {
        const w = chart();

        await w.get('[data-test="chart-table-toggle"]').trigger('click');
        const rows = w.findAll('[data-test="chart-table"] tbody tr');
        expect(rows).toHaveLength(3);
        expect(rows[2]!.text()).toContain('3:45');
    });

    it('says so in words, with a way in, when no figure exists yet', () => {
        const w = chart({
            href: '/invoices',
            series: [{ label: 'net', values: [0, 0, 0] }],
        });

        expect(w.find('svg').exists()).toBe(false);
        expect(w.find('[data-test="chart-table-toggle"]').exists()).toBe(false);
        expect(w.get('[data-test="chart-empty"]').text()).toContain(
            'core:dashboard.chart_empty',
        );
        expect(w.get('[data-test="chart-empty"] a').attributes('href')).toBe(
            '/invoices',
        );
    });

    it('shows money in the currency, months in numbers, one series without a legend', () => {
        const w = chart({
            key: 'invoices.months',
            unit: 'money',
            currency: 'EUR',
            labels: ['2026-11', '2026-12'],
            series: [{ label: 'net', values: [10000, 5000] }],
        });

        expect(
            w.findAll('svg g[tabindex="0"]')[0]!.attributes('aria-label'),
        ).toBe('month 2026-11: net 10000 EUR');
        expect(w.text()).not.toContain('net');
    });

    it('S-2047 draws a month below zero below the line, and says its number with the sign', async () => {
        const w = chart({
            key: 'invoices.months',
            unit: 'money',
            currency: 'BAM',
            labels: ['2027-01', '2027-02', '2027-03'],
            series: [{ label: 'net', values: [500000, -100000, 0] }],
        });
        const line = Number(w.get('[data-test="chart-zero"]').attributes('y1'));
        const ends = (i: number) =>
            w
                .findAll('svg g[tabindex="0"]')
                [i]!.findAll('path')
                .map((path) => {
                    const [start, tip] = [
                        /^M[\d.]+,([\d.]+)/,
                        /Q[\d.]+,([\d.]+)/,
                    ].map((r) => Number(r.exec(path.attributes('d')!)![1]));

                    return [start, tip];
                });

        // From -2,000 to 6,000 in steps of 2,000 on 180 pixels: 45 pixels a step, zero at 12 + 3 x 45.
        expect(line).toBe(147);
        expect(ends(0)).toEqual([[147, 34.5]]);
        expect(ends(1)).toEqual([[147, 169.5]]);
        expect(ends(2)).toEqual([]);
        expect(
            w.findAll('svg g[tabindex="0"]')[1]!.attributes('aria-label'),
        ).toBe('month 2027-02: net -100000 BAM');
        await w.get('[data-test="chart-table-toggle"]').trigger('click');
        expect(
            w.findAll('[data-test="chart-table"] tbody tr')[1]!.text(),
        ).toContain('-100000 BAM');
    });

    it('S-2047 draws a chart with nothing but months below zero, and none is empty for it', () => {
        const w = chart({
            unit: 'money',
            currency: 'EUR',
            labels: ['2027-01', '2027-02'],
            series: [{ label: 'net', values: [0, -80000] }],
        });

        expect(w.find('[data-test="chart-empty"]').exists()).toBe(false);
        expect(w.get('[data-test="chart-zero"]').attributes('y1')).toBe('12');
        expect(w.findAll('svg path')).toHaveLength(1);
    });

    it('S-2047 keeps the axis of a chart without a month below zero, and shows its notes', () => {
        expect(chart().get('[data-test="chart-zero"]').attributes('y1')).toBe(
            '192',
        );
        expect(wrapper!.find('[data-test="chart-notes"]').exists()).toBe(false);
        wrapper!.unmount();
        expect(
            chart({ notes: ['core:dashboard.result_other'] })
                .get('[data-test="chart-notes"]')
                .text(),
        ).toBe('core:dashboard.result_other');
    });
});
