// Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
// SPDX-License-Identifier: AGPL-3.0-only

import { shallowMount } from '@vue/test-utils';
import { flushPromises } from '@vue/test-utils';
import { expect, it, vi } from 'vitest';
import { ref } from 'vue';
import { Button } from '@/components/ui/button';
import { DialogContent } from '@/components/ui/dialog';
import FormDialog from './FormDialog.vue';

const wide = ref(false);
vi.mock('@vueuse/core', async (load) => ({
    ...(await load<object>()),
    useMediaQuery: () => wide,
}));

const dialog = (slots: Record<string, string>) =>
    shallowMount(FormDialog, {
        props: {
            open: true,
            title: 'T',
            save: 'S',
            processing: false,
            steps: ['Edit', 'Preview'],
        },
        slots,
        global: {
            mocks: { $t: (key: string) => key },
            renderStubDefaultSlot: true,
            stubs: { EditorPanes: false },
        },
    });
const steps = (page: ReturnType<typeof dialog>) =>
    page
        .findAllComponents(Button)
        .filter((b) => b.attributes('data-test') === 'dialog-step');
const slots = { default: '<input id="f" />', preview: '<p id="p">shown</p>' };

it('shows the preview beside the fields on a wide screen, without steps', async () => {
    wide.value = true;
    const page = dialog(slots);

    expect(page.find('#f').exists()).toBe(true);
    expect(page.find('#p').exists()).toBe(true);
    expect(steps(page)).toHaveLength(0);
});

// S-1703: below 1024 px the fields and the preview are used one after the other.
it('makes the preview a second step on a narrower screen, and saving goes back to the fields', async () => {
    wide.value = false;
    const page = dialog(slots);
    expect(page.find('#p').exists()).toBe(false);

    steps(page)[1].vm.$emit('click');
    await page.vm.$nextTick();
    expect(page.find('#p').exists()).toBe(true);
    // The fields stay in the form, so their values are saved from here too.
    expect(page.find('#f').element.parentElement?.className).toContain(
        'max-lg:hidden',
    );

    await page.find('form').trigger('submit');
    expect(page.emitted('submit')).toHaveLength(1);
    expect(page.find('#p').exists()).toBe(false);
});

it('stays as it was without a preview', () => {
    wide.value = false;
    const page = dialog({ default: '<input id="f" />' });

    expect(steps(page)).toHaveLength(0);
    expect(page.html()).not.toContain('lg:grid-cols-2');
});

it('keeps what was typed when a finger lands beside the dialog', () => {
    const page = dialog({ default: '<input id="f" />' });
    const event = { preventDefault: vi.fn() };

    page.findComponent(DialogContent).vm.$emit('interactOutside', event);

    expect(event.preventDefault).toHaveBeenCalled();
});

it('goes to the first field the server refused', async () => {
    const page = shallowMount(FormDialog, {
        attachTo: document.body,
        props: { open: true, title: 'T', save: 'S', processing: false },
        slots: {
            default: '<input id="ok" /><input id="bad" aria-invalid="true" />',
        },
        global: {
            mocks: { $t: (key: string) => key },
            renderStubDefaultSlot: true,
            stubs: { EditorPanes: false },
        },
    });

    await page.setProps({ processing: true });
    await page.setProps({ processing: false });
    await flushPromises();

    expect(document.activeElement?.id).toBe('bad');
    page.unmount();
});

it('is wider for a form with two halves', () => {
    const page = shallowMount(FormDialog, {
        props: {
            open: true,
            title: 'T',
            save: 'S',
            processing: false,
            wide: true,
        },
        global: {
            mocks: { $t: (key: string) => key },
            renderStubDefaultSlot: true,
        },
    });

    expect(page.findComponent(DialogContent).attributes('class')).toContain(
        'lg:max-w-4xl',
    );
});
