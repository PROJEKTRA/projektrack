// Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
// SPDX-License-Identifier: AGPL-3.0-only

import { router } from '@inertiajs/vue3';
import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { ref } from 'vue';
import EditorLayout from './EditorLayout.vue';

const wide = ref(true);
vi.mock('@vueuse/core', async (load) => ({
    ...(await load<object>()),
    useMediaQuery: () => wide,
}));
vi.mock('@/i18n/strings', () => ({ t: (key: string) => key }));
vi.mock('@/routes', () => ({ logout: { url: () => '/logout' } }));

beforeEach(() => {
    wide.value = true;
    vi.spyOn(router, 'on').mockImplementation((() => () => {}) as never);
});
afterEach(() => vi.restoreAllMocks());

const open = (
    more: { dirty?: boolean; preview?: boolean; fields?: string } = {},
) =>
    mount(EditorLayout, {
        attachTo: document.body,
        props: {
            title: 'Draft',
            steps: ['Edit', 'Preview'],
            processing: false,
            unsaved: () => more.dirty ?? false,
        },
        slots: {
            default: more.fields ?? '<input id="f" />',
            actions: '<button type="submit" data-test="go">Save</button>',
            ...(more.preview === false
                ? {}
                : { preview: '<p id="p">shown</p>' }),
        },
        global: { mocks: { $t: (key: string) => key } },
    });
const steps = (page: ReturnType<typeof open>) =>
    page.findAll('[data-test="dialog-step"]');

it('shows the preview beside the fields from 1024 px, without steps', () => {
    const page = open();

    expect(page.find('#p').exists()).toBe(true);
    expect(steps(page)).toHaveLength(0);
    expect(page.get('h1').text()).toBe('Draft');
    page.unmount();
});

it('makes the preview a second step on a narrower screen, and saving goes back to the fields', async () => {
    wide.value = false;
    const page = open();
    expect(page.find('#p').exists()).toBe(false);

    await steps(page)[1].trigger('click');
    expect(page.find('#p').exists()).toBe(true);
    expect(page.get('#f').element.parentElement?.className).toContain(
        'max-lg:hidden',
    );

    await page.get('form').trigger('submit');
    expect(page.emitted('save')).toHaveLength(1);
    expect(page.find('#p').exists()).toBe(false);
    page.unmount();
});

it('goes back to the fields when the browser refuses one that is out of sight', async () => {
    wide.value = false;
    const page = open({ fields: '<input id="f" required />' });
    await steps(page)[1].trigger('click');

    await page.get('#f').trigger('invalid');
    await flushPromises();

    expect(page.find('#p').exists()).toBe(false);
    page.unmount();
});

it('has neither steps nor a second column without a preview', () => {
    wide.value = false;
    const page = open({ preview: false });

    expect(steps(page)).toHaveLength(0);
    expect(page.html()).not.toContain('lg:grid');
    page.unmount();
});

it('asks before what was typed is lost by the way back', async () => {
    const ask = vi.spyOn(window, 'confirm').mockReturnValue(false);
    const page = open({ dirty: true });

    await page.get('[data-test="editor-back"]').trigger('click');
    expect(ask).toHaveBeenCalledWith('core:editor.unsaved');
    expect(page.emitted('close')).toBeUndefined();

    ask.mockReturnValue(true);
    await page.get('[data-test="editor-back"]').trigger('click');
    expect(page.emitted('close')).toHaveLength(1);
    page.unmount();
});

it('starts at the first field in sight, not in a closed section', () => {
    const page = open({
        fields: '<details><textarea id="hidden"></textarea></details><input id="first" />',
    });

    expect(document.activeElement?.id).toBe('first');
    page.unmount();
});

it('goes to the first field the server refused', async () => {
    const page = open({
        fields: '<input id="ok" /><input id="bad" aria-invalid="true" />',
    });

    await page.setProps({ processing: true });
    await page.setProps({ processing: false });
    await flushPromises();

    expect(document.activeElement?.id).toBe('bad');
    page.unmount();
});
