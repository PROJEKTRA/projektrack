/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { LayoutGrid } from '@lucide/vue';
import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';
import { SidebarProvider } from '@/components/ui/sidebar';
import NavMain from './NavMain.vue';

vi.mock('@inertiajs/vue3', () => ({
    Link: { props: ['href'], template: '<a :href="href"><slot /></a>' },
    usePage: () => ({ props: { auth: { user: { id: 1 } } } }),
}));
vi.mock('@/composables/useCurrentUrl', async () => {
    const { ref } = await import('vue');

    return { useCurrentUrl: () => ({ currentUrl: ref('/projects') }) };
});

const icon = LayoutGrid;
const items = [
    { title: 'Home', href: '/dashboard', icon },
    { title: 'Projects', href: '/projects', icon, group: 'work' as const },
    { title: 'Tasks', href: '/tasks', icon, group: 'work' as const },
    { title: 'Timesheets', href: '/timesheets', icon, group: 'time' as const },
    { title: 'Absences', href: '/absences', icon, group: 'time' as const },
];

const render = () =>
    mount(
        defineComponent({
            render: () => h(SidebarProvider, null, () => h(NavMain, { items })),
        }),
        { global: { mocks: { $t: (key: string) => key } } },
    );

describe('the mark of the current page in the menu (S-1742)', () => {
    it('is a thin accent line at the start, not a filled block', () => {
        const link = render().find('a[href="/projects"]');
        const classes = link.classes();

        expect(link.attributes('aria-current')).toBe('page');
        expect(link.attributes('data-active')).toBe('true');
        expect(classes).toContain('data-[active=true]:bg-transparent');
        expect(classes).not.toContain('data-[active=true]:bg-sidebar-accent');
        expect(classes).toContain('data-[active=true]:before:w-0.5');
        expect(classes).toContain('data-[active=true]:before:start-0');
        expect(classes).toContain('data-[active=true]:before:bg-sidebar-ring');
        expect(classes).toContain('pointer-coarse:h-10');
    });

    it('runs along the sub-menu that holds the current page, and no other', () => {
        const wrapper = render();

        expect(wrapper.find('#nav-group-work').attributes('data-current')).toBe(
            'true',
        );
        expect(wrapper.find('#nav-group-work').classes()).toContain(
            'before:w-px',
        );
        expect(
            wrapper.find('#nav-group-time').attributes('data-current'),
        ).toBeUndefined();
        expect(wrapper.find('#nav-group-time').classes()).not.toContain(
            'before:w-px',
        );
    });
});
