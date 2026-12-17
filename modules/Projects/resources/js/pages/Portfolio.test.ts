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
});
