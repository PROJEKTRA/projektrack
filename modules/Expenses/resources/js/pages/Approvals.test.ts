// Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
// SPDX-License-Identifier: AGPL-3.0-only

import { mount, shallowMount } from '@vue/test-utils';
import { expect, it, vi } from 'vitest';
import EmptyState from '@/components/EmptyState.vue';
import ExpenseTable from '../components/ExpenseTable.vue';
import MonthNav from '../components/MonthNav.vue';
import Approvals from './Approvals.vue';

vi.mock('@/i18n/strings', () => ({ t: (key: string) => key }));
vi.mock('@/lib/months', () => ({ monthChoices: () => [] }));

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
            address: {},
            choices: { people: [], projects: [] },
            saved: {
                list: 'expenses',
                home: '',
                tiles: true,
                views: [],
                opened: null,
            },
            today: '2026-12-10',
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

it('lists the payments that were taken back, with who, when and why (S-1832)', () => {
    const undone = {
        paid_back_on: '2026-12-05',
        reference: 'TR-1',
        paid_by: 'Amra',
        undone_at: '2026-12-06T09:00:00+00:00',
        undone_by: 'Lena',
        reason: 'Wrong person',
    };
    const row = { id: '1', status: 'approved', paid_back_on: null };
    const list = (undone_payments: unknown[]) =>
        mount(Approvals, {
            props: {
                month: '2026-12',
                previous: '2026-11',
                next: '2027-01',
                waiting: [],
                decided: [{ ...row, undone_payments }],
                limit: 100,
                seen: '',
                payment: null,
                address: {},
                choices: { people: [], projects: [] },
                saved: {
                    list: 'expenses',
                    home: '',
                    tiles: true,
                    views: [],
                    opened: null,
                },
                today: '2026-12-10',
                tabs: { own: true, approve: true, manage: false },
            } as never,
            shallow: true,
            global: {
                mocks: { $t: (key: string) => key },
                stubs: {
                    ExpenseTable: {
                        props: ['rows'],
                        template:
                            '<div><slot v-for="r in rows" :row="r" /></div>',
                    },
                },
            },
        }).find('[data-test="undone-payments"]');

    expect(list([]).exists()).toBe(false);
    expect(list([undone]).text()).toContain('Wrong person');
});

it('says which month the open and the paid back list follow, and nothing for all', () => {
    const hint = (payment: string | null) =>
        mountWith([], [], payment).find('[data-test="payment-month-hint"]');

    expect(hint('open').text()).toBe('expenses:approvals.open_all_months');
    expect(hint('paid').text()).toBe('expenses:approvals.paid_in_month');
    expect(hint(null).exists()).toBe(false);
});

it('names who approved an expense, and for whom as a deputy (S-1844)', () => {
    const text = (decided: object | null) =>
        mount(Approvals, {
            props: {
                month: '2026-08',
                previous: '2026-07',
                next: '2026-09',
                waiting: [],
                decided: [
                    {
                        id: '1',
                        status: 'approved',
                        paid_back_on: null,
                        decided,
                    },
                ],
                limit: 100,
                seen: '',
                payment: null,
                standsFor: [{ name: 'Amra', until: '2026-08-14' }],
                address: {},
                choices: { people: [], projects: [] },
                saved: {
                    list: 'expenses',
                    home: '',
                    tiles: true,
                    views: [],
                    opened: null,
                },
                today: '2026-12-10',
                tabs: { own: true, approve: true, manage: false },
            } as never,
            shallow: true,
            global: {
                mocks: {
                    $t: (key: string, args?: object) =>
                        key + JSON.stringify(args ?? ''),
                },
                stubs: {
                    ExpenseTable: {
                        props: ['rows'],
                        template:
                            '<div><slot v-for="r in rows" :row="r" /></div>',
                    },
                },
            },
        });

    expect(text(null).find('[data-test="decided-by"]').exists()).toBe(false);
    expect(text(null).find('[data-test="stands-for"]').text()).toContain(
        'Amra',
    );
    expect(
        text({ by: 'Emir', for: null }).find('[data-test="decided-by"]').text(),
    ).toContain('Emir');
    expect(
        text({ by: 'Emir', for: 'Amra' })
            .find('[data-test="decided-by"]')
            .text(),
    ).toContain('by_for');
});

it('hides the approved ones when only waiting ones are asked for (S-1852)', () => {
    const page = shallowMount(Approvals, {
        props: {
            month: '2026-11',
            previous: '2026-10',
            next: '2026-12',
            waiting: [],
            decided: [],
            limit: 100,
            seen: '',
            payment: null,
            address: { state: 'waiting', month: 'last' },
            choices: { people: [{ value: 'e', text: 'Emir' }], projects: [] },
            saved: {
                list: 'expenses',
                home: '',
                tiles: true,
                views: [],
                opened: null,
            },
            today: '2026-12-10',
            tabs: { own: true, approve: true, manage: false },
        } as never,
        global: { mocks: { $t: (key: string) => key } },
    });

    expect(page.findComponent(MonthNav).exists()).toBe(false);
});
