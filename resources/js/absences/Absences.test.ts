/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { parseHalves } from '../../../modules/Absences/resources/js/halves';
import Absences from '../../../modules/Absences/resources/js/pages/Absences.vue';
import Approvals from '../../../modules/Absences/resources/js/pages/Approvals.vue';
import Team from '../../../modules/Absences/resources/js/pages/Team.vue';

/*
 * S-0998: own absences, the team calendar and the approval list.
 */

const post = vi.hoisted(() => vi.fn());

/* eslint-disable vue/one-component-per-file */
vi.mock('@inertiajs/vue3', async () => {
    const { defineComponent, h, reactive } = await import('vue');

    return {
        Head: defineComponent({ render: () => null }),
        Link: defineComponent({
            props: { href: { type: [String, Object], default: '' } },
            setup:
                (_, { slots }) =>
                () =>
                    h('a', slots.default?.()),
        }),
        router: { delete: vi.fn() },
        useForm: (data: Record<string, unknown>) => {
            const form = reactive({
                ...data,
                errors: {},
                processing: false,
                clearErrors: vi.fn(),
                reset: vi.fn(),
                post: (url: string) => post(url, { ...form }),
            });

            return form;
        },
    };
});
vi.mock('@/i18n/strings', () => ({ t: (id: string) => id }));
vi.mock('@/i18n/formats', () => ({
    formatPlain: (n: number) => String(n),
    formatDay: (date: string) => date,
    formatMonth: (month: string) => month,
    formatsLocale: () => 'en',
}));

const global = { mocks: { $t: (id: string) => id } };
const tabs = { request: true, approve: true, manage: false };

describe('days as typed', () => {
    it('takes whole and half days in both notations and nothing else', () => {
        expect(['20', '2.5', '2,5', ' 0 ', '3.0'].map(parseHalves)).toEqual([
            40, 5, 5, 0, 6,
        ]);
        expect(['', '-1', '2.25', '1e2', 'x', '1000'].map(parseHalves)).toEqual(
            [null, null, null, null, null, null],
        );
    });
});

describe('Absences', () => {
    const absence = {
        id: 'a1',
        type: 'vacation',
        status: 'approved',
        start_date: '2026-12-22',
        end_date: '2026-12-23',
        halves: 3,
        note: null,
        decision_note: null,
        deputy: null,
        decided_by: 'Amra',
        can_cancel: true,
    };
    const page = (more = {}) =>
        mount(Absences, {
            props: {
                year: 2026,
                balance: {
                    entitled: 40,
                    carried: 3,
                    approved: 3,
                    requested: 0,
                    left: 40,
                },
                absences: [
                    absence,
                    { ...absence, id: 'a2', can_cancel: false },
                ],
                types: ['vacation', 'sick'],
                deputies: [],
                today: '2026-12-10',
                tabs,
                ...more,
            },
            global,
        });

    it('shows half days as days and offers to cancel only what may be cancelled', () => {
        const wrapper = page();
        expect(wrapper.get('[data-test="balance-carried"]').text()).toBe('1.5');
        expect(wrapper.findAll('[data-test="cancel"]')).toHaveLength(1);
        expect(wrapper.find('[data-test="tab-approvals"]').exists()).toBe(true);
        expect(wrapper.find('[data-test="tab-manage"]').exists()).toBe(false);
    });
});

describe('Team', () => {
    it('shows types and days off in words and offers cancelling only with an id', () => {
        const wrapper = mount(Team, {
            props: {
                month: '2026-11',
                previous: '2026-10',
                next: '2026-12',
                today: '2026-11-05',
                more: false,
                days: [
                    {
                        date: '2026-11-24',
                        weekend: false,
                        planned: 2,
                        there: 2,
                    },
                    {
                        date: '2026-11-25',
                        weekend: false,
                        planned: 2,
                        there: 2,
                    },
                ],
                people: [
                    {
                        id: 'u1',
                        name: 'Amra',
                        off: { '2026-11-25': 'Statehood Day' },
                        absences: {
                            '2026-11-24': [
                                {
                                    id: null,
                                    type: 'absent',
                                    half: true,
                                    waiting: false,
                                },
                            ],
                        },
                    },
                    {
                        id: 'u2',
                        name: 'Emir',
                        off: [],
                        absences: {
                            '2026-11-24': [
                                {
                                    id: 'a1',
                                    type: 'vacation',
                                    half: false,
                                    waiting: true,
                                },
                            ],
                        },
                    },
                ],
                tabs,
            },
            global,
        });

        const other = wrapper.get('[data-test="absence-u1-2026-11-24"]');
        expect(other.element.tagName).toBe('SPAN');
        expect(other.text()).toContain('absences:type.absent, absences:half');
        const own = wrapper.get('[data-test="absence-u2-2026-11-24"]');
        expect(own.element.tagName).toBe('BUTTON');
        expect(own.text()).toContain(
            'absences:type.vacation, absences:waiting',
        );
        expect(wrapper.text()).toContain('Statehood Day');
    });
});

describe('Approvals', () => {
    it('sends the chosen requests with the decision', async () => {
        const request = {
            id: 'a1',
            person: 'Amra',
            type: 'absent',
            start_date: '2026-11-24',
            end_date: '2026-11-24',
            halves: 2,
            deputy: null,
            note: null,
            left: null,
            first_by: null,
            waits_for: null,
            conflicts: [],
            booked: 0,
        };
        const wrapper = mount(Approvals, {
            props: {
                requests: [request, { ...request, id: 'a2', booked: 2 }],
                tabs,
            },
            global,
        });
        // Only the row with booked time says so.
        expect(
            wrapper.text().match(/approvals\.booked|already booked/g),
        ).toHaveLength(1);
        expect(
            wrapper.get('[data-test="approve"]').attributes('disabled'),
        ).toBeDefined();
        await wrapper.get('[data-test="select-all"]').setValue(true);
        await wrapper.get('[data-test="approve"]').trigger('click');

        expect(post).toHaveBeenCalledWith(
            expect.any(String),
            expect.objectContaining({ ids: ['a1', 'a2'], decision: 'approve' }),
        );
    });
});
