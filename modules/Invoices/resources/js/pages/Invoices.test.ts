// Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
// SPDX-License-Identifier: AGPL-3.0-only

import { shallowMount } from '@vue/test-utils';
import { expect, it, vi } from 'vitest';
import { Button } from '@/components/ui/button';
import Invoices from './Invoices.vue';

vi.mock('@/i18n/strings', () => ({ t: (key: string) => key }));
vi.mock('@/i18n/formats', () => ({
    formatDay: (v: string) => v,
    formatMoney: (v: number) => String(v),
}));
vi.mock('@/lib/rateClasses', () => ({ rateClasses: () => [] }));

const tests = (canCreate: boolean, canDesign: boolean) =>
    shallowMount(Invoices, {
        props: {
            filters: {},
            invoices: { data: [], prev_page_url: null, next_page_url: null },
            open: false,
            companies: [],
            projects: [],
            from: '2026-12-01',
            to: '2026-12-31',
            canCreate,
            canDesign,
        } as never,
        global: {
            mocks: { $t: (key: string) => key },
            stubs: {
                DropdownMenu: { template: '<div><slot /></div>' },
                DropdownMenuTrigger: { template: '<div><slot /></div>' },
            },
        },
    })
        .findAllComponents(Button)
        .map((b) => b.attributes('data-test'));

it('keeps the quiet links in a menu on a phone, and no empty menu without them', () => {
    expect(tests(true, true)).toContain('invoice-more');
    expect(tests(false, true)).toContain('invoice-more');
    expect(tests(false, false)).not.toContain('invoice-more');
});
