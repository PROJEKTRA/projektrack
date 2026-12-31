/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */
import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import EarnedValue from './EarnedValue.vue';

vi.mock('@inertiajs/vue3', () => ({
    Head: { template: '<i />' },
    Link: { template: '<a><slot /></a>' },
    usePage: () => ({ props: {} }),
}));
vi.mock('@/i18n/strings', () => ({
    t: (id: string, values?: Record<string, unknown>) =>
        values ? `${id} ${Object.values(values).join(' ')}` : id,
}));

const hours = {
    planned_minutes: 9600,
    earned_minutes: 5400,
    approved_minutes: 6240,
    outside_minutes: 0,
    at_completion_minutes: 11093,
    difference_minutes: 1493,
};
const page = (forecast: Record<string, unknown> = {}) =>
    mount(EarnedValue, {
        props: {
            project: { id: 'p1', number: 'P-1', name: 'Website' },
            forecast: {
                day: '2027-03-31',
                percent_complete: 56,
                hours,
                without_planned_hours: [],
                ...forecast,
            },
        },
        global: { mocks: { $t: (id: string) => id } },
    });

describe('earned value', () => {
    it('shows hours only to who may not see cost', () => {
        const hoursOnly = page();
        expect(
            hoursOnly.get('[data-test="earned-hours_at_completion"] dd').text(),
        ).toBe('184:53');
        expect(hoursOnly.find('[data-test="in_money"]').exists()).toBe(false);
        expect(hoursOnly.find('[data-test="hints"]').exists()).toBe(false);
    });

    it('says not known and what to enter', () => {
        const gaps = page({
            percent_complete: 0,
            hours: {
                ...hours,
                earned_minutes: 0,
                at_completion_minutes: null,
                difference_minutes: null,
            },
            cost: {
                currency: 'BAM',
                planned_minor: 640000,
                planned_value_minor: null,
                earned_minor: 0,
                actual_minor: null,
                outside_minor: 20000,
                without_cost: 2,
                expenses_other: 0,
                cost_index: null,
                time_index: null,
                at_completion_minor: null,
                difference_minor: null,
            },
            without_planned_cost: ['Support'],
            without_days: ['Launch'],
        });
        expect(gaps.get('[data-test="earned-cost_index"] dd').text()).toBe(
            'controlling:earned.not_known',
        );
        const hints = gaps.get('[data-test="hints"]').text();
        for (const part of ['enter_percent', 'Support', 'Launch', 'cost 2']) {
            expect(hints).toContain(part);
        }
        expect(gaps.find('[data-test="earned-outside_cost"]').exists()).toBe(
            true,
        );
    });
});
