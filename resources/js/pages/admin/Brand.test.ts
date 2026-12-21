// Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
// SPDX-License-Identifier: AGPL-3.0-only

import { mount } from '@vue/test-utils';
import { expect, it, vi } from 'vitest';
import Brand from './Brand.vue';

vi.mock('@inertiajs/vue3', async () => ({
    ...(await vi.importActual<Record<string, unknown>>('@inertiajs/vue3')),
    Head: { render: () => null },
}));
vi.mock('@/i18n/strings', () => ({ t: (key: string) => key }));

const page = (primaryColor: string | null, faviconUrl: string | null = null) =>
    mount(Brand, {
        props: {
            profile: {
                product_name: null,
                primary_color: primaryColor,
                email_sender_name: null,
            },
            instanceName: 'Projektrack',
            logoUrl: null,
            faviconUrl,
        },
        global: {
            mocks: { $t: (key: string) => key },
        },
    });

it('shows the standard colour with its value and a mark while the field is empty', () => {
    const empty = page(null);
    const swatch = empty.find('#primary_color').element as HTMLInputElement;

    expect(swatch.value).toBe('#005eff');
    expect(empty.get('[data-test="brand-color-value"]').text()).toBe('#005eff');
    expect(empty.text()).toContain('core:brand.color_default');

    const own = page('#112233');
    expect((own.find('#primary_color').element as HTMLInputElement).value).toBe(
        '#112233',
    );
    expect(own.text()).not.toContain('core:brand.color_default');
});

it('chooses the logo with a labelled button instead of the browser file field', () => {
    const brand = page(null);
    const input = brand.get('#logo');

    expect(input.classes()).toContain('sr-only');
    expect(brand.findAll('label[for="logo"]').map((l) => l.text())).toContain(
        'core:brand.logo_choose',
    );
    expect(brand.get('[data-test="brand-logo-name"]').text()).toBe(
        'core:brand.logo_none',
    );
});

it('shows the icon of the tab with its own remove box, apart from the logo (S-1726)', () => {
    const none = page(null);
    expect(none.find('[data-test="brand-favicon"]').exists()).toBe(false);
    expect(none.text()).not.toContain('core:brand.remove_favicon');

    const own = page(null, '/brand/favicon/01J0000000000000000000000');
    expect(own.get('[data-test="brand-favicon"]').attributes('src')).toBe(
        '/brand/favicon/01J0000000000000000000000',
    );
    expect(own.text()).toContain('core:brand.remove_favicon');
    expect(own.find('[data-test="brand-logo"]').exists()).toBe(false);
});
