/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */
import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import RevenueForecast from './RevenueForecast.vue';

vi.mock('@inertiajs/vue3', () => ({
    Head: { template: '<i />' },
    Link: { template: '<a><slot /></a>' },
    usePage: () => ({ props: {} }),
}));
vi.mock('@/i18n/strings', () => ({
    t: (id: string, values?: Record<string, unknown>) =>
        values ? `${id} ${Object.values(values).join(' ')}` : id,
}));

const parts = {
    currency: 'BAM',
    approved_minor: 300000,
    repeated_minor: 50000,
    planned_minor: 600000,
    agreed_minor: 0,
    late_minor: 0,
    sum_minor: 950000,
};
const page = (forecast: Record<string, unknown> = {}) =>
    mount(RevenueForecast, {
        props: {
            forecast: {
                months: ['2027-04'],
                rows: [{ month: '2027-04', ...parts }],
                sums: [parts],
                total: {
                    currency: 'BAM',
                    minor: 950000,
                    months: [{ month: '2027-04', minor: 950000 }],
                    converted: false,
                    missing: [],
                },
                beside: {
                    without_rate_minutes: 0,
                    without_days_minutes: 0,
                    agreed: [],
                    agreed_hidden: false,
                },
                quotes: null,
                ...forecast,
            },
        },
        global: {
            mocks: {
                $t: (id: string, values?: Record<string, unknown>) =>
                    values ? `${id} ${Object.values(values).join(' ')}` : id,
            },
            stubs: { RevenueTabs: true },
        },
    });

describe('expected revenue', () => {
    it('marks what is late and keeps the rest beside the sum', () => {
        const late = page({
            rows: [{ month: '2027-04', ...parts, late_minor: 100000 }],
            beside: {
                without_rate_minutes: 1200,
                without_days_minutes: 0,
                agreed: [],
                agreed_hidden: false,
            },
            quotes: {
                open: [{ currency: 'BAM', count: 1, minor: 800000 }],
                accepted: [],
            },
        });
        expect(late.get('[data-test="late"]').text()).toContain('1');
        const beside = late.get('[data-test="beside"]').text();
        expect(beside).toContain('controlling:forecast.without_rate 20:00');
        expect(beside).toContain('controlling:forecast.quotes_open');
        expect(late.find('[data-test="total"]').exists()).toBe(false);
    });

    it('names the four sources when nothing is expected', () => {
        const none = page({ rows: [], sums: [] });
        expect(none.findAll('[data-test="empty"] a')).toHaveLength(4);
        expect(none.find('[data-test="forecast"]').exists()).toBe(false);
    });
});
