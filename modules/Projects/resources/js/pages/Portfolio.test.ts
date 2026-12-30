/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import Portfolio from './Portfolio.vue';

vi.mock('@inertiajs/vue3', () => ({
    router: {},
    Head: { template: '<i />' },
    Link: { props: ['href'], template: '<a><slot /></a>' },
}));

describe('portfolio', () => {
    it('can be sorted by number and client also where their columns are hidden', () => {
        const wrapper = mount(Portfolio, {
            props: {
                status: null,
                group: null,
                sort: 'name',
                dir: 'asc',
                filters: {},
                limit: 500,
                truncated: false,
                columns: [],
                statuses: [],
                fields: [],
                canEdit: false,
                groups: [
                    {
                        key: null,
                        label: '',
                        rows: [],
                        sum: {
                            projects: 0,
                            planned_minutes: 0,
                            booked_minutes: 0,
                        },
                    },
                ],
            },
            global: {
                mocks: { $t: (key: string) => key },
                stubs: { ProjectListTabs: true, Heading: true },
            },
        });
        const name = wrapper
            .findAll('thead th')
            .find((th) => th.find('[data-test="sort-name"]').exists());

        for (const key of ['number', 'company']) {
            expect(
                name?.find(`[data-test="sort-${key}-narrow"]`).exists(),
            ).toBe(true);
        }
    });

    it('says that nobody leads and nothing is planned instead of leaving the cells empty', () => {
        const wrapper = mount(Portfolio, {
            props: {
                status: null,
                group: null,
                sort: 'name',
                dir: 'asc',
                filters: {},
                limit: 500,
                truncated: false,
                columns: [],
                statuses: [],
                fields: [],
                canEdit: false,
                groups: [
                    {
                        key: null,
                        label: '',
                        rows: [
                            {
                                id: 'p-1',
                                number: 'P-1',
                                name: 'GG Operations',
                                status: 'active',
                                company: 'Example Ltd',
                                lead: null,
                                health: 'green',
                                health_unknown: ['margin'],
                                planned_minutes: null,
                                booked_minutes: 0,
                                milestone: null,
                                fields: {},
                            },
                        ],
                        sum: {
                            projects: 1,
                            planned_minutes: 0,
                            booked_minutes: 0,
                        },
                    },
                ],
            },
            global: {
                mocks: { $t: (key: string) => key },
                stubs: { ProjectListTabs: true, Heading: true },
            },
        });
        const row = wrapper.get('[data-test="project"]').text();

        expect(row).toContain('projects:portfolio.unassigned');
        expect(row).toContain('projects:portfolio.not_planned');
        // A plain "Good" would hide that a rule could not be counted.
        expect(row).toContain('projects:health_reason.unknown');
    });

    it('has no health column when no row carries a health (BL-124)', () => {
        const show = (health?: 'green') =>
            mount(Portfolio, {
                props: {
                    status: null,
                    group: null,
                    sort: 'name',
                    dir: 'asc',
                    filters: {},
                    limit: 500,
                    truncated: false,
                    columns: [],
                    statuses: [],
                    fields: [],
                    canEdit: false,
                    groups: [
                        {
                            key: null,
                            label: '',
                            rows: [
                                {
                                    id: 'p-1',
                                    number: 'P-1',
                                    name: 'Alpha',
                                    status: 'active',
                                    company: 'Example Ltd',
                                    lead: null,
                                    ...(health ? { health } : {}),
                                    planned_minutes: null,
                                    booked_minutes: 0,
                                    milestone: null,
                                    fields: {},
                                },
                            ],
                            sum: {
                                projects: 1,
                                planned_minutes: 0,
                                booked_minutes: 0,
                            },
                        },
                    ],
                },
                global: {
                    mocks: { $t: (key: string) => key },
                    stubs: { ProjectListTabs: true, Heading: true },
                },
            });

        expect(show().find('[data-test="sort-health"]').exists()).toBe(false);
        expect(show('green').find('[data-test="sort-health"]').exists()).toBe(
            true,
        );
    });
});
