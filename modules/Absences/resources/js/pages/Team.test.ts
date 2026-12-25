/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { reactive } from 'vue';
import Team from './Team.vue';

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
            post: vi.fn(),
        }),
}));
vi.mock('@/i18n/strings', () => ({ t: (id: string) => id }));
vi.mock('@/i18n/formats', () => ({
    // As in Arabic: a number that is not formatted stays in Western digits.
    formatPlain: (n: number) =>
        String(n).replace(/\d/g, (d) => '٠١٢٣٤٥٦٧٨٩'[Number(d)]),
    formatDay: (date: string) => date,
    formatMonth: (month: string) => month,
}));

function mountTeam() {
    return mount(Team, {
        props: {
            month: '2026-12',
            previous: '2026-11',
            next: '2027-01',
            today: '2026-12-02',
            days: [
                { date: '2026-12-01', weekend: false },
                { date: '2026-12-02', weekend: false },
                { date: '2026-12-03', weekend: false },
            ],
            people: [
                {
                    id: 'u1',
                    name: 'Ana',
                    off: { '2026-12-03': 'Statehood Day' },
                    absences: {
                        '2026-12-01': [
                            {
                                id: null,
                                type: 'vacation',
                                half: false,
                                waiting: false,
                            },
                        ],
                    },
                },
                {
                    id: 'u2',
                    name: 'Mirza',
                    off: [],
                    absences: {
                        '2026-12-02': [
                            {
                                id: null,
                                type: 'sick',
                                half: true,
                                waiting: false,
                            },
                        ],
                    },
                },
            ],
            more: false,
            tabs: { request: true, approve: false, manage: false },
        } as never,
        global: {
            mocks: { $t: (id: string) => id },
            stubs: { Heading: true, AbsenceTabs: true, FormDialog: true },
        },
    });
}

describe('team calendar', () => {
    it('explains the letters with a legend of the types in the table', () => {
        const legend = mountTeam().get('[data-test="team-legend"]');

        expect(legend.text()).toContain('absences:type.vacation');
        expect(legend.text()).toContain('absences:type.sick');
        expect(legend.text()).not.toContain('absences:type.travel');
    });

    it('names the holidays in the months shown', () => {
        const holidays = mountTeam().get('[data-test="team-holidays"]');

        expect(holidays.text()).toContain('2026-12-03');
        expect(holidays.text()).toContain('Statehood Day');
    });

    it('writes the days in the digits of the person (S-1784)', () => {
        const days = mountTeam()
            .findAll('thead span[aria-hidden]')
            .map((d) => d.text())
            .join(' ');

        expect(days).toContain('٢');
        expect(days).not.toMatch(/\d/);
    });

    it('keeps the name column narrow and marks today for the scroll', () => {
        const w = mountTeam();

        expect(w.get('tbody th').classes()).toContain('max-w-24');
        expect(w.get('tbody th').classes()).toContain('truncate');
        expect(w.findAll('[data-today]')).toHaveLength(1);
    });
});
