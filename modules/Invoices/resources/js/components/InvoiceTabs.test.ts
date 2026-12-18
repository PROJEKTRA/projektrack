// Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
// SPDX-License-Identifier: AGPL-3.0-only

import { shallowMount } from '@vue/test-utils';
import { expect, it, vi } from 'vitest';
import ModuleTabs from '@/components/ModuleTabs.vue';
import InvoiceTabs from './InvoiceTabs.vue';

const country = vi.hoisted(() => ({ value: null as string | null }));
vi.mock('@inertiajs/vue3', async () => ({
    ...(await vi.importActual<Record<string, unknown>>('@inertiajs/vue3')),
    usePage: () => ({ props: { country: country.value } }),
}));
vi.mock('@/i18n/strings', () => ({ t: (key: string) => key }));

const keys = (current: string) =>
    shallowMount(InvoiceTabs, {
        props: { current },
        global: { mocks: { $t: (key: string) => key } },
    })
        .findComponent(ModuleTabs)
        .props('items')
        .map((item) => item.key);

it('shows the sales tax tab for US companies and whenever it is the open page', () => {
    country.value = 'DE';
    expect(keys('all')).not.toContain('sales_tax');
    expect(keys('sales_tax')).toContain('sales_tax');

    country.value = 'US';
    expect(keys('all')).toContain('sales_tax');
});
