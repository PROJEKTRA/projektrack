/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { mount } from '@vue/test-utils';
import type { VueWrapper } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import Project from '../../../modules/Projects/resources/js/pages/Project.vue';
import type {
    PackageData,
    ProjectDetails,
} from '../../../modules/Projects/resources/js/types';

/*
 * P-5: a parent work package shows its own figures and, beside them, those
 * including its sub-packages.
 */

// Stand-ins for the Inertia components, not components of the app.
vi.mock('@inertiajs/vue3', async () => {
    const { defineComponent, reactive } = await import('vue');

    return {
        Head: defineComponent({ render: () => null }),
        Link: 'a',
        usePage: () => ({ props: { modules: ['projects'] } }),
        router: { post: vi.fn(), delete: vi.fn() },
        useForm: (data: Record<string, unknown>) =>
            reactive({
                ...data,
                errors: {},
                processing: false,
                post: vi.fn(),
                reset: vi.fn(),
            }),
    };
});
vi.mock('@/i18n/strings', () => ({
    t: (id: string, params?: Record<string, unknown>) =>
        params ? `${id} ${Object.values(params).join(' ')}` : id,
}));
vi.mock('@/i18n/formats', () => ({
    formatMoney: (minor: number, currency: string) => `${minor} ${currency}`,
    formatNumber: (value: number) => String(value),
}));

let wrapper: VueWrapper | null = null;

afterEach(() => {
    wrapper?.unmount();
    wrapper = null;
});

function workPackage(
    id: string,
    parent: string | null,
    more: Partial<PackageData>,
): PackageData {
    return {
        id,
        parent_id: parent,
        contract_id: null,
        wbs_code: parent ? '1.1' : '1',
        name: id,
        status: 'open',
        planned_minutes: null,
        billable: true,
        service_category: null,
        start_date: null,
        end_date: null,
        booked_minutes: 0,
        percent_complete: 0,
        owner_id: null,
        assignee_ids: [],
        role_ids: [],
        ...more,
    };
}

function page(packages: PackageData[]): VueWrapper {
    const project: ProjectDetails = {
        id: 'p',
        number: 'P-00001',
        name: 'GG',
        company: 'Customer',
        status: 'active',
        billing_model: 'time_and_material',
        budget_minutes: null,
        booked_minutes: 0,
        health: 'green',
        company_id: 'c',
        currency: 'EUR',
        client_rounding: { rounding: 1, minimum: 0 },
        amber_percent: 90,
        start_date: null,
        end_date: null,
        members: [],
        contracts: [],
        work_packages: packages,
        wbs_seen: '',
    };

    return mount(Project, {
        props: {
            project,
            kickoff: { closed: false, points: [] },
            copyForm: null,
            form: {
                companies: [],
                billingModels: [],
                statuses: [],
                currency: 'EUR',
                can: {
                    edit: false,
                    money: false,
                    members: false,
                    contracts: false,
                    wbs: false,
                },
            },
            origin: null,
            users: [],
            roles: [],
            contractTypes: [],
            categories: [],
            jobRoles: [],
            today: '2026-12-14',
        },
        global: {
            mocks: { $t: (id: string) => id },
            stubs: {
                ProjectDialog: true,
                ContractDialog: true,
                PackageDialog: true,
                HealthBadge: true,
            },
        },
    });
}

describe('a parent work package', () => {
    it('shows its own figures and those including its sub-packages', () => {
        wrapper = page([
            workPackage('parent', null, {
                planned_minutes: 600,
                booked_minutes: 60,
                approved_minutes: 60,
                billable_minutes: 60,
                sales_minor: 10000,
                without_sales: 0,
                planned_cost_minor: 60000,
                cost_minor: 6000,
                without_cost: 0,
                including_children: {
                    planned_minutes: 780,
                    booked_minutes: 135,
                    approved_minutes: 105,
                    billable_minutes: 105,
                    sales_minor: 17500,
                    without_sales: 0,
                    planned_cost_minor: 80000,
                    without_planned_cost: 1,
                    cost_minor: 10500,
                    without_cost: 0,
                },
            }),
            workPackage('child', 'parent', {
                booked_minutes: 75,
                approved_minutes: 45,
                billable_minutes: 45,
            }),
        ]);

        const own = wrapper.findAll('[data-test="package-figures"]');
        expect(own).toHaveLength(2);
        expect(own[0]!.find('[data-test="package-approved"]').text()).toContain(
            '1:00',
        );

        const all = wrapper.findAll('[data-test="package-including-children"]');
        expect(all).toHaveLength(1);
        expect(all[0]!.text()).toContain('projects:figures.including_children');
        expect(all[0]!.find('[data-test="including-booked"]').text()).toContain(
            '2:15 13:00',
        );
        expect(
            all[0]!.find('[data-test="including-approved"]').text(),
        ).toContain('1:45');
        expect(
            all[0]!.find('[data-test="including-planned_cost"]').text(),
        ).toContain('80000 EUR');
        expect(all[0]!.find('[data-test="including-cost"]').text()).toContain(
            '10500 EUR',
        );
        expect(all[0]!.find('[data-test="including-value"]').text()).toContain(
            '17500 EUR',
        );
        expect(
            all[0]!.find('[data-test="including-without_planned_cost"]').text(),
        ).toContain('1');
    });

    it('shows time only to those who may not see values', () => {
        wrapper = page([
            workPackage('parent', null, {
                booked_minutes: 60,
                approved_minutes: 60,
                billable_minutes: 60,
                including_children: {
                    planned_minutes: null,
                    booked_minutes: 135,
                    approved_minutes: 105,
                    billable_minutes: 105,
                },
            }),
            workPackage('child', 'parent', {}),
        ]);

        const all = wrapper.find('[data-test="package-including-children"]');
        expect(all.find('[data-test="including-booked"]').text()).toContain(
            '2:15',
        );
        expect(all.find('[data-test="including-approved"]').exists()).toBe(
            true,
        );
        expect(all.find('[data-test="including-cost"]').exists()).toBe(false);
        expect(all.find('[data-test="including-value"]').exists()).toBe(false);
    });
});
