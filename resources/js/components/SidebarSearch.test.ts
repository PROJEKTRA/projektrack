/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';
import { SidebarProvider } from '@/components/ui/sidebar';
import { commandPaletteOpen } from '@/composables/useCommandPalette';
import SidebarSearch from './SidebarSearch.vue';

const $t = (key: string) => key;

const render = () =>
    mount(
        defineComponent({
            render: () => h(SidebarProvider, null, () => h(SidebarSearch)),
        }),
        { global: { mocks: { $t } } },
    );

const field = '[data-test="sidebar-search"]';

afterEach(() => {
    commandPaletteOpen.value = false;
    vi.unstubAllGlobals();
    vi.restoreAllMocks();
});

describe('the search field of the menu (S-1742)', () => {
    it('names itself, shows the shortcut and opens the command palette', async () => {
        const button = render().find(field);

        expect(button.element.tagName).toBe('BUTTON');
        expect(button.attributes('aria-label')).toBe('core:nav.search');
        expect(button.attributes('aria-keyshortcuts')).toBe('Control+K Meta+K');
        expect(button.find('kbd').text()).toBe('core:search.shortcut');
        expect(button.find('kbd').attributes('dir')).toBe('ltr');
        expect(button.classes()).toContain('h-10');

        await button.trigger('click');

        expect(commandPaletteOpen.value).toBe(true);
    });

    it('shows the key of an Apple keyboard there', () => {
        vi.spyOn(navigator, 'userAgent', 'get').mockReturnValue(
            'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7)',
        );

        expect(render().find('kbd').text()).toBe('⌘K');
    });

    it('leaves a phone with the magnifier of the header only', async () => {
        vi.stubGlobal('matchMedia', () => ({
            matches: true,
            addEventListener: () => {},
            removeEventListener: () => {},
        }));
        const wrapper = render();
        await flushPromises();

        expect(wrapper.find(field).exists()).toBe(false);
    });
});
