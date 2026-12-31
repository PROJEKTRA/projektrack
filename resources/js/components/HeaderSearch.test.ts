/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { mount } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { commandPaletteOpen } from '@/composables/useCommandPalette';
import HeaderSearch from './HeaderSearch.vue';

const $t = (key: string) => key;

const render = () => mount(HeaderSearch, { global: { mocks: { $t } } });

const field = '[data-test="header-search"]';

afterEach(() => {
    commandPaletteOpen.value = false;
    vi.restoreAllMocks();
});

describe('the search field of the top bar (S-2126)', () => {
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
});
