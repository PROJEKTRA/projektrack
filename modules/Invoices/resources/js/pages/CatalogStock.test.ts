// Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
// SPDX-License-Identifier: AGPL-3.0-only

import { router, useForm } from '@inertiajs/vue3';
import { shallowMount } from '@vue/test-utils';
import { beforeEach, expect, it, vi } from 'vitest';
import FormDialog from '@/components/FormDialog.vue';
import Catalog from './Catalog.vue';

vi.mock('@/i18n/strings', () => ({ t: (key: string) => key }));
vi.mock('@inertiajs/vue3', async (load) => {
    const { reactive } = await import('vue');

    return {
        ...(await load<object>()),
        router: { get: vi.fn() },
        usePage: () => ({ props: {} }),
        useForm: vi.fn((data: Record<string, unknown>) =>
            reactive({
                ...data,
                errors: {},
                processing: false,
                clearErrors: vi.fn(),
                reset: vi.fn(),
                post: vi.fn(),
            }),
        ),
    };
});

beforeEach(() => vi.mocked(useForm).mockClear());

const item = {
    name: 'Cable',
    description: 'Cable',
    unit: 'piece',
    unit_price: '5.00',
    currency: 'EUR',
    locale: 'en',
    rate_class: 'standard',
    stock_negative: false,
};
const mountPage = () =>
    shallowMount(Catalog, {
        props: {
            items: [
                { ...item, id: 'a', stock_kept: true, stock: '7' },
                { ...item, id: 'b', stock_kept: false, stock: '0' },
            ],
            country: 'DE',
            rateClasses: ['standard'],
            currency: 'EUR',
            locale: 'en',
            history: null,
        },
        global: {
            mocks: { $t: (key: string) => key },
            renderStubDefaultSlot: true,
        },
    });
type Movement = {
    kind: string;
    quantity: string;
    post: ReturnType<typeof vi.fn>;
};
const movement = () =>
    vi
        .mocked(useForm)
        .mock.results.map((r) => r.value as unknown as Movement)
        .find((form) => 'quantity' in form)!;

it('opens the stock of an item that keeps one, shows its movements and records one (S-1741)', async () => {
    const page = mountPage();
    expect(page.find('[data-test="stock-b"]').exists()).toBe(false);

    await page.find('[data-test="stock-a"]').trigger('click');
    expect(vi.mocked(router.get).mock.calls[0][1]).toEqual({ stock: 'a' });

    await page.setProps({
        history: {
            item_id: 'a',
            movements: [
                {
                    id: 'm',
                    kind: 'delivery',
                    quantity: '-3',
                    reason: null,
                    note: 'DN-2026-0001',
                    at: '2026-11-05T09:00:00+00:00',
                },
            ],
        },
    });
    expect(page.get('[data-test="movements"]').text()).toContain(
        'DN-2026-0001',
    );

    movement().quantity = '4';
    page.findAllComponents(FormDialog)
        .find((d) => d.props('title') === 'invoices:stock.of')!
        .vm.$emit('submit');
    expect(movement().post.mock.calls[0][0]).toContain('a/movements');
});
