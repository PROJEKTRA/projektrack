/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import ModuleTabs from './ModuleTabs.vue';

vi.mock('@inertiajs/vue3', () => ({
    Link: {
        props: ['href'],
        template: '<a :href="href"><slot /></a>',
    },
}));

const items = [
    { key: 'list', text: 'List', href: '/list' },
    { key: 'board', text: 'Board', href: '/board' },
    {
        key: 'settings',
        text: 'Settings',
        href: '/settings',
        show: false,
    },
];

describe('module tabs', () => {
    it('lists the views the person may open and marks the current one', () => {
        const w = mount(ModuleTabs, {
            props: { items, current: 'board', label: 'Tasks' },
        });
        const links = w.findAll('a');

        expect(links.map((a) => a.text())).toEqual(['List', 'Board']);
        expect(links[1]!.attributes('aria-current')).toBe('page');
        expect(links[0]!.attributes('aria-current')).toBeUndefined();
        expect(links[0]!.attributes('data-test')).toBe('tab-list');
        expect(w.get('nav').attributes('aria-label')).toBe('Tasks');
    });

    it('keeps a test name of its own', () => {
        const w = mount(ModuleTabs, {
            props: {
                items: [items[0]!, { ...items[1]!, test: 'day-view' }],
                current: 'list',
                label: 'Time',
            },
        });

        expect(w.find('[data-test="day-view"]').exists()).toBe(true);
    });

    it('shows nothing when there is only one view', () => {
        const w = mount(ModuleTabs, {
            props: { items: [items[0]!], current: 'list', label: 'Tasks' },
        });

        expect(w.find('nav').exists()).toBe(false);
    });
});
