/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { mount } from '@vue/test-utils';
import { expect, it, vi } from 'vitest';
import SharedLayout from '@/layouts/SharedLayout.vue';
import AuthLayout from '@/layouts/AuthLayout.vue';

const page = vi.hoisted(() => ({
    props: { name: '', brand: { logoUrl: null, links: {} as object } },
}));
vi.mock('@inertiajs/vue3', async () => {
    const { h } = await import('vue');

    return {
        usePage: () => page,
        Link: { render: () => h('a') },
    };
});

const at = (layout: typeof SharedLayout | typeof AuthLayout) =>
    mount(layout, {
        global: { mocks: { $t: (key: string) => key, $page: page } },
    });

it.each([SharedLayout, AuthLayout])(
    'S-1884 has the own addresses at the foot, without telling where a visitor comes from',
    (layout) => {
        page.props.brand.links = {
            help: null,
            legalNotice: 'https://example.com/notice',
            privacy: null,
            terms: 'https://example.com/terms',
        };
        const links = at(layout).findAll('[data-test="legal-links"] a');
        expect(links.map((a) => [a.text(), a.attributes('href')])).toEqual([
            ['core:links.legal_notice', 'https://example.com/notice'],
            ['core:links.terms', 'https://example.com/terms'],
        ]);
        expect(
            links.every((a) => a.attributes('rel') === 'noopener noreferrer'),
        ).toBe(true);

        page.props.brand.links = {
            help: null,
            legalNotice: null,
            privacy: null,
            terms: null,
        };
        expect(at(layout).find('[data-test="legal-links"]').exists()).toBe(
            false,
        );
    },
);
