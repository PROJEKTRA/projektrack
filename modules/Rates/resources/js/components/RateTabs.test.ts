/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import RateTabs from './RateTabs.vue';

const auth = vi.hoisted(() => ({ permissions: [] as string[] }));

vi.mock('@inertiajs/vue3', () => ({
    usePage: () => ({ props: { auth } }),
    Link: {
        props: ['href'],
        template: '<a><slot /></a>',
    },
}));

function shown(...permissions: string[]): string[] {
    auth.permissions = permissions;
    const w = mount(RateTabs, {
        props: { current: 'rates' },
        global: { mocks: { $t: (key: string) => key } },
    });

    return w.findAll('a').map((a) => a.attributes('data-test') ?? '');
}

describe('rate tabs', () => {
    // Every rates page also asks for rates.view_sales.
    it('offers no view that the server would refuse', () => {
        expect(shown('rates.manage', 'rates.view_cost')).toEqual([]);
        expect(shown('rates.manage', 'rates.view_sales')).toEqual([
            'tab-rates',
            'tab-roles',
            'tab-surcharges',
        ]);
        expect(
            shown('rates.manage', 'rates.view_cost', 'rates.view_sales'),
        ).toEqual(['tab-rates', 'tab-roles', 'tab-surcharges', 'tab-margin']);
        // One view alone needs no row of tabs.
        expect(shown('rates.view_cost', 'rates.view_sales')).toEqual([]);
    });
});
