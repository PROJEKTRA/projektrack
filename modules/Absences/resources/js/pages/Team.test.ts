/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { reactive } from 'vue';
import Team from './Team.vue';

const get = vi.hoisted(() => vi.fn());
// Stand-ins for the Inertia pieces, not components of the app.
vi.mock('@inertiajs/vue3', () => ({
    router: { get },
    Head: { template: '<i />' },
    Link: {
        props: ['href'],
        template: '<a :href="href.url ?? href"><slot /></a>',
    },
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
vi.mock('@/i18n/strings', () => ({
    t: (id: string, args?: object) =>
        args ? `${id} ${Object.values(args).join('/')}` : id,
}));
vi.mock('@/i18n/formats', () => ({
    // As in Arabic: a number that is not formatted stays in Western digits.
    formatPlain: (n: number) =>
        String(n).replace(/\d/g, (d) => '٠١٢٣٤٥٦٧٨٩'[Number(d)]),
    formatDay: (date: string) => date,
    formatMonth: (month: string) => month,
}));

function mountTeam(more: object = {}) {
    return mount(Team, {
        props: {
            month: '2026-12',
            previous: '2026-11',
            next: '2027-01',
            today: '2026-12-02',
            days: [
                { date: '2026-12-01', weekend: false, planned: 4, there: 2 },
                { date: '2026-12-02', weekend: false, planned: 4, there: 3 },
                { date: '2026-12-03', weekend: false, planned: 0, there: 0 },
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
            ...more,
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

    it('says above the names how many are there, as a number and in words (S-1843)', () => {
        const cells = mountTeam().findAll('[data-test="there"] td');

        expect(cells.map((c) => c.get('.sr-only').text())).toEqual([
            'absences:team.there_of ١/٢',
            'absences:team.there_of ١.٥/٢',
            'absences:team.nobody',
        ]);
        expect(cells[0]!.get('[aria-hidden]').text()).toBe('١');
        expect(cells[2]!.find('[aria-hidden]').exists()).toBe(false);
    });

    it('chooses a project and keeps the period', async () => {
        const w = mountTeam({
            view: 'quarter',
            projects: [{ id: 'p1', name: 'Website' }],
            project: null,
        });

        await w.get('select').setValue('p1');
        expect(get.mock.calls[0]![0]).toContain('view=quarter');
        expect(get.mock.calls[0]![0]).toContain('project_id=p1');
    });

    it('leaves the year for last month (QA of 0.28, L2)', () => {
        const months = Array.from({ length: 12 }, (_, i) => ({
            month: `2026-${String(i + 1).padStart(2, '0')}`,
            away: [],
            elsewhere: [],
            waiting: 0,
        }));
        const last = (view: string, people?: object[]) =>
            mountTeam({ view, ...(people ? { people } : {}) })
                .get('[data-test="team-last-month"]')
                .attributes('href');
        expect(last('quarter')).toContain('view=quarter');
        const href = last('year', [{ id: 'u1', name: 'Ana', months }]);
        expect(href).toContain('month=last');
        expect(href).not.toContain('view=');
    });

    it('shows a year with a row for each person and opens a month', () => {
        const months = Array.from({ length: 12 }, (_, i) => ({
            month: `2026-${String(i + 1).padStart(2, '0')}`,
            away: i === 11 ? { vacation: 5 } : [],
            elsewhere: i === 10 ? { remote: 40 } : [],
            waiting: i === 11 ? 2 : 0,
        }));
        const w = mountTeam({
            view: 'year',
            project: 'p1',
            projects: [{ id: 'p1', name: 'Website' }],
            people: [{ id: 'u1', name: 'Ana', months }],
        });

        expect(w.findAll('tbody td')).toHaveLength(12);
        expect(
            w.get('[data-test="year-u1-2026-12"]').get('.sr-only').text(),
        ).toBe('absences:type.vacation: ٢.٥, absences:waiting: ١');
        expect(w.get('[data-test="year-u1-2026-01"]').text()).toBe('');
        // Work from elsewhere is said, but is no day absent.
        const remote = w.get('[data-test="year-u1-2026-11"]');
        expect(remote.get('.sr-only').text()).toBe('absences:type.remote: ٢٠');
        expect(remote.get('[aria-hidden]').text()).toBe('(٢٠)');
        // Only days on which anybody would work count for the fewest.
        expect(w.get('[data-test="fewest"]').text()).toContain(
            '2026-12-01: absences:team.there_of ١/٢',
        );
        const open = w.get('[data-test="open-2026-12"]').attributes('href');
        expect(open).toContain('project_id=p1');
        expect(open).not.toContain('view=');
    });

    it('names the day on which most are missing, not one on which few work anyway', () => {
        const w = mountTeam({
            view: 'year',
            people: [],
            days: [
                { date: '2026-11-07', weekend: true, planned: 2, there: 2 },
                { date: '2026-11-10', weekend: false, planned: 20, there: 6 },
                { date: '2026-11-11', weekend: false, planned: 20, there: 18 },
            ],
        });

        expect(w.get('[data-test="fewest"]').text()).toContain('2026-11-10');
        expect(w.get('[data-test="fewest"]').text()).not.toContain(
            '2026-11-07',
        );
        // The number is of who is missing.
        expect(w.get('[data-test="fewest"] [aria-hidden]').text()).toBe('٧');
    });

    it('names no day of a month in which nobody is missing', () => {
        const w = mountTeam({
            view: 'year',
            people: [],
            days: [
                { date: '2026-11-07', weekend: true, planned: 2, there: 2 },
                { date: '2026-11-10', weekend: false, planned: 20, there: 20 },
            ],
        });

        expect(w.get('[data-test="fewest"]').text()).not.toContain('2026-11');
    });
});
