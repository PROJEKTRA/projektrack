/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import Utilization from './Utilization.vue';

vi.mock('@inertiajs/vue3', () => ({
    Head: { template: '<i />' },
    Link: { template: '<a><slot /></a>' },
    usePage: () => ({ props: { auth: { permissions: [] } } }),
    useForm: (data: Record<string, unknown>) => ({
        ...data,
        errors: {},
        processing: false,
        get: vi.fn(),
    }),
}));
vi.mock('@/i18n/strings', () => ({
    t: (id: string, values?: Record<string, unknown>) =>
        values ? `${id} ${Object.values(values).join(' ')}` : id,
}));

const page = (
    share: Record<string, unknown> = {},
    values: Record<string, unknown> = {},
) =>
    mount(Utilization, {
        props: {
            from: '2027-03-08',
            to: '2027-03-14',
            share: {
                available_minutes: 1920,
                assumed: false,
                booked_minutes: 1800,
                customer_minutes: 1440,
                open_minutes: 0,
                booked_percent: 94,
                utilization_percent: 75,
                ...share,
            },
            periods: [
                { key: 'this_month', from: '2027-03-01', to: '2027-03-31' },
            ],
            ...values,
        },
        global: { mocks: { $t: (id: string) => id } },
    });

describe('own utilization', () => {
    it('shows hours and shares of the example', () => {
        const text = (key: string) =>
            page().get(`[data-test="utilization-${key}"] dd`).text();
        expect(text('available')).toBe('32:00');
        expect(text('booked')).toBe('30:00');
        expect(text('booked_percent')).toContain('94');
        expect(text('share')).toContain('75');
    });

    it('says not known instead of 0 percent and why', () => {
        const none = page({
            available_minutes: 0,
            booked_percent: null,
            utilization_percent: null,
        });
        expect(none.get('[data-test="utilization-share"] dd').text()).toBe(
            'timesheets:utilization.not_known',
        );
        expect(none.find('[data-test="nothing-available"]').exists()).toBe(
            true,
        );
        const off = page({ available_minutes: null });
        expect(off.find('[data-test="no-absences"]').exists()).toBe(true);
        expect(off.get('[data-test="utilization-available"] dd').text()).toBe(
            'timesheets:utilization.not_known',
        );
    });

    it('says when eight hours a day were taken', () => {
        expect(page().find('[data-test="assumed"]').exists()).toBe(false);
        expect(
            page({ assumed: true }).find('[data-test="assumed"]').exists(),
        ).toBe(true);
    });

    it('says who looked, and on the page of another person that it is written down', () => {
        const own = page(
            {},
            { looks: [{ name: 'Amra', count: 3, day: '2027-03-12' }] },
        );
        expect(own.get('[data-test="looks"] li').text()).toContain('Amra');
        expect(own.text()).toContain('timesheets:utilization.description');
        expect(own.text()).not.toContain('description_other');
        expect(
            page({}, { person: { id: '1', name: 'Emir' } }).text(),
        ).toContain('timesheets:utilization.description_other');
    });
});
