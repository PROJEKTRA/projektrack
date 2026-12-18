// Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
// SPDX-License-Identifier: AGPL-3.0-only

import { shallowMount } from '@vue/test-utils';
import { expect, it, vi } from 'vitest';
import EmptyState from '@/components/EmptyState.vue';
import ExpenseTable from '../components/ExpenseTable.vue';
import MonthNav from '../components/MonthNav.vue';
import Approvals from './Approvals.vue';

vi.mock('@/i18n/strings', () => ({ t: (key: string) => key }));

const mountWith = (
    waiting: unknown[],
    decided: unknown[],
    payment: string | null = null,
) =>
    shallowMount(Approvals, {
        props: {
            month: '2026-12',
            previous: '2026-11',
            next: '2027-01',
            waiting,
            decided,
            limit: 100,
            seen: '',
            payment,
            tabs: { own: true, approve: true, manage: false },
        } as never,
        global: { mocks: { $t: (key: string) => key } },
    });

it('says once that nothing is there, and keeps the month reachable', () => {
    const page = mountWith([], []);

    expect(page.findAllComponents(EmptyState)).toHaveLength(1);
    expect(page.text()).not.toContain('expenses:empty');
    expect(page.findAllComponents(ExpenseTable)).toHaveLength(0);
    expect(page.findComponent(MonthNav).exists()).toBe(true);
});

it('still names the empty month when something else is waiting', () => {
    const row = { id: '1', status: 'submitted', invoice: null };
    const page = mountWith([row], []);

    expect(page.findAllComponents(EmptyState)).toHaveLength(0);
    expect(page.text()).toContain('expenses:empty');
});

it('says which month the open and the paid back list follow, and nothing for all', () => {
    const hint = (payment: string | null) =>
        mountWith([], [], payment).find('[data-test="payment-month-hint"]');

    expect(hint('open').text()).toBe('expenses:approvals.open_all_months');
    expect(hint('paid').text()).toBe('expenses:approvals.paid_in_month');
    expect(hint(null).exists()).toBe(false);
});
