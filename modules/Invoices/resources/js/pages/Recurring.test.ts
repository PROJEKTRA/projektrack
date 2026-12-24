// Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
// SPDX-License-Identifier: AGPL-3.0-only

import { shallowMount } from '@vue/test-utils';
import { expect, it, vi } from 'vitest';
import EmptyState from '@/components/EmptyState.vue';
import FormDialog from '@/components/FormDialog.vue';
import { Button } from '@/components/ui/button';
import Recurring from './Recurring.vue';

vi.mock('@/i18n/strings', () => ({ t: (key: string) => key }));
vi.mock('@/i18n/formats', () => ({
    formatDay: (v: string) => v,
    formatMoney: (v: number) => String(v),
}));
vi.mock('@/lib/rateClasses', () => ({ rateClasses: () => [] }));

it('offers the first plan in the empty state, for those who may create one', async () => {
    const mountWith = (canCreate: boolean) =>
        shallowMount(Recurring, {
            props: { plans: [], companies: [], canCreate } as never,
            global: {
                mocks: { $t: (key: string) => key },
                stubs: { EmptyState: false },
            },
        });
    const action = (page: ReturnType<typeof mountWith>) =>
        page
            .findComponent(EmptyState)
            .findAllComponents(Button)
            .find((b) => b.attributes('data-test') === 'new-recurring-empty');

    const page = mountWith(true);
    expect(page.findComponent(EmptyState).exists()).toBe(true);
    action(page)!.vm.$emit('click');
    await page.vm.$nextTick();
    expect(page.findComponent(FormDialog).props('open')).toBe(true);

    expect(action(mountWith(false))).toBeUndefined();
});

it('lists contracts without a recurring invoice and fills the dialog from the one asked for (S-1722)', () => {
    const contract = {
        id: 'c1',
        number: 'R-1',
        company_id: 'k1',
        company: 'Example Client',
        currency: 'BAM',
        start_date: '2027-01-01',
        end_date: null,
    };
    const page = shallowMount(Recurring, {
        props: {
            plans: [],
            companies: [],
            canCreate: true,
            uncovered: [contract],
            setUp: 'c1',
        } as never,
        global: {
            mocks: { $t: (key: string) => key },
            stubs: { FormDialog: { template: '<div><slot /></div>' } },
        },
    });

    expect(page.find('[data-test="set-up-c1"]').exists()).toBe(true);
    expect(page.get('[data-test="agreed-client"]').text()).toContain(
        'Example Client',
    );
    expect(page.get('[data-test="agreed-client"]').text()).toContain('BAM');
    expect(page.findAll('[name="title"]').length).toBeGreaterThan(0);
});
