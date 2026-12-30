/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { shallowMount } from '@vue/test-utils';
import { expect, it, vi } from 'vitest';
import HealthReasons from '../components/HealthReasons.vue';
import Projects from './Projects.vue';

vi.mock('@inertiajs/vue3', () => ({
    router: {},
    Head: { template: '<i />' },
    Link: { props: ['href'], template: '<a><slot /></a>' },
}));

it('says beside a good light what could not be counted (S-1921)', () => {
    const list = shallowMount(Projects, {
        props: {
            projects: {
                data: [
                    {
                        id: 'p-1',
                        number: 'P-1',
                        name: 'Website',
                        status: 'active',
                        company: 'Demo d.o.o.',
                        billing_model: 'time_and_material',
                        booked_minutes: 0,
                        health: 'green',
                        health_reasons: [],
                        health_unknown: ['margin'],
                    },
                ],
                prev_page_url: null,
                next_page_url: null,
            },
            status: 'active',
            filters: {},
            form: {
                companies: [],
                billingModels: [],
                statuses: [],
                currency: 'BAM',
                can: {
                    edit: false,
                    money: false,
                    members: false,
                    contracts: false,
                    wbs: false,
                },
            },
        },
        global: { mocks: { $t: (key: string) => key } },
    });
    expect(list.findComponent(HealthReasons).props('unknown')).toEqual([
        'margin',
    ]);
});
