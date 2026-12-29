/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import Privacy from './Privacy.vue';
import TeamUtilization from './TeamUtilization.vue';

const { put } = vi.hoisted(() => ({ put: vi.fn() }));
vi.mock('@inertiajs/vue3', () => ({
    Head: { template: '<i />' },
    Link: { template: '<a><slot /></a>' },
    router: { put },
    useForm: (data: Record<string, unknown>) => ({
        ...data,
        errors: {},
        processing: false,
        put: vi.fn(),
    }),
}));
vi.mock('@/i18n/strings', () => ({
    t: (id: string, values?: Record<string, unknown>) =>
        values ? `${id} ${Object.values(values).join(' ')}` : id,
}));

const mocks = {
    $t: (id: string, values?: Record<string, unknown>) =>
        values ? `${id} ${Object.values(values).join(' ')}` : id,
};
const known = {
    month: '2027-03',
    state: 'known',
    available_minutes: 7200,
    customer_minutes: 3480,
    customer_open_minutes: 0,
    utilization_percent: 48,
    points: -12,
};
const page = (cell: Record<string, unknown>, values = {}) =>
    mount(TeamUtilization, {
        props: {
            step: 'teams',
            least: 3,
            months: [{ month: '2027-03', open: false, locked: true }],
            rows: [
                {
                    department: { id: 'a', name: 'Consulting' },
                    target_percent: 60,
                    people: [],
                    months: [{ ...known, ...cell } as never],
                },
            ],
            canAim: false,
            ...values,
        },
        global: { mocks },
    });

describe('utilization of teams', () => {
    it('shows the share and says in words how far the target is', () => {
        const cell = page({}).get('[data-test="cell"]');
        expect(cell.text()).toContain('48');
        expect(cell.get('[data-test="distance"]').text()).toBe(
            'timesheets:teams.below 12',
        );
        expect(cell.find('[data-test="not-approved"]').exists()).toBe(false);
    });

    it('names the hours not approved yet', () => {
        expect(
            page({ customer_open_minutes: 480 })
                .get('[data-test="not-approved"]')
                .text(),
        ).toContain('8:00');
    });

    it('says too few people instead of a number', () => {
        const wrapper = page(
            {},
            {
                rows: [
                    {
                        department: { id: 'a', name: 'Consulting' },
                        target_percent: null,
                        people: [],
                        months: [{ month: '2027-03', state: 'few' }],
                    },
                ],
            },
        );
        expect(wrapper.get('[data-test="cell"]').text()).toBe(
            'timesheets:teams.few',
        );
    });

    it('lets only who may set a target and takes an empty one back', async () => {
        expect(page({}).find('[data-test="target"]').exists()).toBe(false);
        await page({}, { canAim: true })
            .get('[data-test="target"]')
            .setValue('');
        expect(put.mock.calls[0]?.[1]).toEqual({
            department_id: 'a',
            percent: null,
        });
    });
});

describe('who sees figures of people', () => {
    const privacy = (canChange: boolean) =>
        mount(Privacy, {
            props: { step: 'teams', least: 3, canChange },
            global: { mocks },
        });

    it('says to everybody what holds now, and lets only who may change it', () => {
        expect(privacy(false).get('[data-test="now"]').text()).toContain(
            'timesheets:privacy.step.teams_help 3',
        );
        expect(privacy(false).find('form').exists()).toBe(false);
        expect(privacy(true).find('[data-test="step-people"]').exists()).toBe(
            true,
        );
    });
});
