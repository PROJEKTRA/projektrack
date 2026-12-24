/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { mount } from '@vue/test-utils';
import { afterEach, describe, expect, it } from 'vitest';
import { nextTick } from 'vue';
import type { Named } from '../types';
import TextArea from './TextArea.vue';

const PEOPLE = [
    { id: '1', name: 'Amira Hodžić' },
    { id: '2', name: 'Amir Kovač', away: '2026-12-31' },
];

afterEach(() => {
    document.body.innerHTML = '';
});

function field(people?: Named[]) {
    const w = mount(TextArea, {
        attachTo: document.body,
        props: {
            name: 'body',
            label: 'Comment',
            modelValue: '',
            people,
            'onUpdate:modelValue': (value: string) =>
                void w.setProps({ modelValue: value }),
        },
        global: { mocks: { $t: (id: string) => id } },
    });
    const area = w.get('textarea');
    const press = async (key: string) => {
        const event = new KeyboardEvent('keydown', {
            key,
            bubbles: true,
            cancelable: true,
        });
        area.element.dispatchEvent(event);
        await nextTick();
        await nextTick();

        return event;
    };

    return { w, area, press };
}

describe('a name after "@" in a text (S-1755)', () => {
    it('is chosen with the arrow keys and Enter, the cursor behind it', async () => {
        const { w, area, press } = field(PEOPLE);
        await area.setValue('Hi @ami');

        expect(w.findAll('[role="option"]')).toHaveLength(2);
        expect(area.attributes('aria-activedescendant')).toBe(
            w.findAll('[role="option"]')[0].attributes('id'),
        );

        await press('ArrowDown');
        const enter = await press('Enter');

        expect(enter.defaultPrevented).toBe(true);
        expect(area.element.value).toBe('Hi @Amir Kovač ');
        expect(area.element.selectionStart).toBe('Hi @Amir Kovač '.length);
        expect(w.find('[role="option"]').exists()).toBe(false);
    });

    it('is chosen by tapping, and what follows stays', async () => {
        const { w, area } = field(PEOPLE);
        await area.setValue('@hod, please');
        area.element.setSelectionRange(4, 4);
        await area.trigger('click');
        await w.get('[role="option"]').trigger('mousedown');
        await nextTick();

        expect(area.element.value).toBe('@Amira Hodžić , please');
    });

    it('is left alone after Escape, and Enter makes a new line again', async () => {
        const { w, area, press } = field(PEOPLE);
        await area.setValue('@ami');
        const escape = await press('Escape');

        // The window around the field stays open.
        expect(escape.defaultPrevented).toBe(true);
        expect(w.find('[role="option"]').exists()).toBe(false);
        expect((await press('Enter')).defaultPrevented).toBe(false);
        expect((await press('Escape')).defaultPrevented).toBe(false);
    });

    it('is not offered in a field without people', async () => {
        const { w, area, press } = field();
        await area.setValue('@ami');

        expect(w.find('[role="listbox"]').exists()).toBe(false);
        expect((await press('Enter')).defaultPrevented).toBe(false);
    });
});
