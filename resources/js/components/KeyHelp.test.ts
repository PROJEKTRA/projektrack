/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

import { mount } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, nextTick } from 'vue';
import {
    keysOpen,
    noteKeys,
    switchShortcuts,
    useShortcuts,
} from '@/lib/shortcuts';
import KeyHelp from './KeyHelp.vue';

const props = vi.hoisted(() => ({ commandWindow: false }));
vi.mock('@inertiajs/vue3', () => ({ usePage: () => ({ props }) }));

const run = vi.fn();
const Page = defineComponent({
    components: { KeyHelp },
    setup() {
        useShortcuts({
            c: { text: 'page.new', run },
            e: { text: 'page.edit', run, on: () => false },
        });
        noteKeys([{ keys: ['↑', '↓'], text: 'page.arrows' }]);

        return {};
    },
    template: '<div><input class="field" /><KeyHelp /></div>',
});
const press = async (key: string, at: Element = document.body) => {
    at.dispatchEvent(
        new KeyboardEvent('keydown', { key, bubbles: true, cancelable: true }),
    );
    await nextTick();
    await nextTick();
};
const shown = () => document.querySelector('[data-test=keys]')?.textContent;
let wrapper: ReturnType<typeof mount>;
const start = () => {
    wrapper = mount(Page, {
        attachTo: document.body,
        global: { mocks: { $t: (key: string) => key } },
    });
};

afterEach(() => {
    keysOpen.value = false;
    switchShortcuts(false);
    wrapper.unmount();
    run.mockClear();
});

describe('KeyHelp (S-1814)', () => {
    it('opens with "?" and lists what works everywhere and here for this person', async () => {
        start();
        await press('?');
        expect(shown()).toContain('core:keys.search');
        expect(shown()).toContain('page.new');
        expect(shown()).toContain('page.arrows');
        expect(shown()).not.toContain('page.edit');
    });

    it('lists the key of the assistant only where there is one (S-1861)', async () => {
        start();
        await press('?');
        expect(shown()).not.toContain('core:keys.assistant');
        keysOpen.value = false;
        wrapper.unmount();
        props.commandWindow = true;
        start();
        await press('?');
        expect(shown()).toContain('core:keys.assistant');
        props.commandWindow = false;
    });

    it('leaves "?" and the keys of the page alone while somebody writes', async () => {
        start();
        const field = document.querySelector('.field')!;
        await press('?', field);
        await press('c', field);
        expect(shown()).toBeUndefined();
        expect(run).not.toHaveBeenCalled();
    });

    it('does nothing for a key the person may not use', async () => {
        start();
        await press('e');
        expect(run).not.toHaveBeenCalled();
        await press('c');
        expect(run).toHaveBeenCalledOnce();
    });

    it('still opens when the single keys are switched off, and lists only what works', async () => {
        start();
        switchShortcuts(true);
        await press('c');
        expect(run).not.toHaveBeenCalled();
        await press('?');
        expect(shown()).toContain('core:keys.on');
        expect(shown()).toContain('page.arrows');
        expect(shown()).not.toContain('page.new');
    });
});
