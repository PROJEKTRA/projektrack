// Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
// SPDX-License-Identifier: AGPL-3.0-only

import { mount, shallowMount } from '@vue/test-utils';
import { expect, it, vi } from 'vitest';
import { nextTick, reactive } from 'vue';
import TextField from '@/components/TextField.vue';
import LinesEditor from './LinesEditor.vue';

vi.mock('@/lib/rateClasses', () => ({ rateClasses: () => [] }));

const line = {
    description: '',
    quantity: '1',
    unit: 'piece',
    unit_price: '',
    rate_class: 'standard',
};

it('offers a line discount only where the server takes one', () => {
    const names = (noDiscount: boolean) =>
        shallowMount(LinesEditor, {
            props: { modelValue: [line], errors: {}, noDiscount },
            global: { mocks: { $t: (key: string) => key } },
        })
            .findAllComponents(TextField)
            .map((field) => field.attributes('name') ?? field.props('name'));

    expect(names(false)).toContain('lines.0.discount');
    expect(names(true)).not.toContain('lines.0.discount');
});

it('puts a removed line back with its place, and moves the focus to the way back', async () => {
    const lines = reactive([
        { ...line, description: 'first' },
        { ...line, description: 'second' },
    ]);
    const editor = mount(LinesEditor, {
        attachTo: document.body,
        props: { modelValue: lines, errors: {}, noDiscount: true },
        global: { mocks: { $t: (key: string) => key } },
    });

    await editor.findAll('[data-test="remove-line"]')[0]!.trigger('click');
    await nextTick();

    expect(lines.map((l) => l.description)).toEqual(['second']);
    const undo = editor.find('[data-test="undo-remove-line"]');
    expect(document.activeElement).toBe(undo.element);

    await undo.trigger('click');

    expect(lines.map((l) => l.description)).toEqual(['first', 'second']);
    expect(editor.find('[data-test="undo-remove-line"]').exists()).toBe(false);
    editor.unmount();
});

it('asks a touch screen for the decimal keyboard on quantity, price and discount', () => {
    const editor = mount(LinesEditor, {
        props: { modelValue: [{ ...line }], errors: {} },
        global: { mocks: { $t: (key: string) => key } },
    });
    const mode = (name: string) =>
        editor.get(`input[name="lines.0.${name}"]`).attributes('inputmode');

    expect(mode('quantity')).toBe('decimal');
    expect(mode('unit_price')).toBe('decimal');
    expect(mode('discount')).toBe('decimal');
    // The description stays on the normal keyboard.
    expect(
        editor.get('input[name="lines.0.description"]').attributes('inputmode'),
    ).toBeUndefined();
});
