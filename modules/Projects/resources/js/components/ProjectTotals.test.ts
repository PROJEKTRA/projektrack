/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import type { ProjectDetails } from '../types';
import ProjectTotals from './ProjectTotals.vue';

vi.mock('@inertiajs/vue3', () => ({
    Link: { template: '<a><slot /></a>' },
    usePage: () => ({ props: { auth: { permissions: [] } } }),
}));
vi.mock('@/i18n/strings', () => ({ t: (id: string) => id }));

const totals = (values: Record<string, number>) =>
    mount(ProjectTotals, {
        props: {
            canPlan: false,
            project: {
                currency: 'BAM',
                budget_minutes: null,
                work_packages: [{}],
                totals: {
                    booked_minutes: 600,
                    approved_minutes: 600,
                    planned_minutes: 1200,
                    percent_complete: 50,
                    ...values,
                },
            } as unknown as ProjectDetails,
        },
        global: { mocks: { $t: (id: string) => id } },
    }).text();

describe('plan and actual of a project', () => {
    it('says that few people worked in the place of cost and margin, and still shows what was bought (S-2038)', () => {
        const text = totals({ few_people: 1, purchased_minor: 30000 });
        expect(text).toContain('projects:figures.few_people');
        expect(text).toContain('300');
        expect(text).not.toContain('projects:figures.margin');
    });

    it('shows cost where it is sent, and nothing of it where the person has no right', () => {
        const cost = totals({ cost_minor: 40000, cost_total_minor: 40000 });
        expect(cost).toContain('400');
        expect(cost).not.toContain('projects:figures.few_people');
        expect(totals({})).not.toContain('projects:figures.few_people');
    });
});
