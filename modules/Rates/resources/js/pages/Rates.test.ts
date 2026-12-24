// Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
// SPDX-License-Identifier: AGPL-3.0-only
// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { expect, it, vi } from 'vitest';
import Rates from './Rates.vue';

vi.mock('@/i18n/strings', () => ({ t: (key: string) => key }));
vi.mock('@/i18n/formats', () => ({
    formatDay: (v: string) => v,
    formatMoney: (v: number) => String(v),
}));

it('leads to the page of the work roles instead of a list of its own (S-1746)', () => {
    const page = mount(Rates, {
        shallow: true,
        props: {
            rules: [],
            exchange: [],
            kinds: ['sales'],
            scopes: [],
            choices: { job_role: [{ value: 'a', text: 'Lead' }] },
            currency: 'EUR',
            today: '2026-12-22',
            assignments: [],
        } as never,
        global: {
            mocks: { $t: (key: string) => key },
            stubs: {
                Button: { template: '<div><slot /></div>' },
                Link: { template: '<a><slot /></a>' },
            },
        },
    });

    expect(page.get('[data-test="all-roles"]').text()).toBe('rates:roles.all');
    expect(page.find('[data-test="role-list"]').exists()).toBe(false);
});
