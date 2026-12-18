/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { reactive } from 'vue';
import Periods from './Periods.vue';

// Stand-ins for the Inertia pieces, not components of the app.
vi.mock('@inertiajs/vue3', () => ({
    Head: { template: '<i />' },
    Link: { props: ['href'], template: '<a :href="href"><slot /></a>' },
    useForm: (data: Record<string, unknown>) =>
        reactive({
            ...data,
            errors: {},
            processing: false,
            reset: vi.fn(),
            clearErrors: vi.fn(),
            transform() {
                return this;
            },
            post: vi.fn(),
        }),
}));
vi.mock('@/i18n/strings', () => ({ t: (id: string) => id }));
vi.mock('@/i18n/formats', () => ({
    formatDay: (date: string) => date,
    formatMonth: () => '12.2026',
}));

const entry = {
    id: 'e1',
    user_id: 'u1',
    user: 'Ana',
    date: '2026-12-02',
    project: 'GG Operations',
    package: 'Consulting',
    duration_minutes: 60,
    billable_minutes: 60,
    description: null,
    status: 'approved',
    corrects_id: null,
    correction_reason: null,
};

function mountPeriods(entries: unknown[]) {
    return mount(Periods, {
        props: {
            month: '2026-12',
            previous: '2026-11',
            next: '2027-01',
            locked: false,
            canCorrect: false,
            me: 'u2',
            unapproved: 0,
            previousPage: null,
            nextPage: null,
            entries,
        } as never,
        global: {
            mocks: { $t: (id: string) => id },
            stubs: { Heading: true, FormDialog: true },
        },
    });
}

describe('month close', () => {
    it('keeps the lock button off, quiet and explained while the month has no time', () => {
        const w = mountPeriods([]);
        const lock = w.get('[data-test="lock"]');

        expect(lock.attributes('disabled')).toBeDefined();
        expect(lock.attributes('data-variant')).toBe('secondary');
        expect(w.get('[data-test="lock-hint"]').text()).toBe(
            'timesheets:periods.lock_hint',
        );
    });

    it('offers the lock as the main action once there is time', () => {
        const w = mountPeriods([entry]);
        const lock = w.get('[data-test="lock"]');

        expect(lock.attributes('disabled')).toBeUndefined();
        expect(lock.attributes('data-variant')).toBe('default');
        expect(w.find('[data-test="lock-hint"]').exists()).toBe(false);
    });

    it('shows the state of the month beside its title', () => {
        const w = mountPeriods([entry]);

        expect(w.get('[data-test="period-state"]').text()).toBe(
            'timesheets:periods.open',
        );
    });
});
