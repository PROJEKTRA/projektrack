/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { mount } from '@vue/test-utils';
import { afterEach, describe, expect, it } from 'vitest';
import { nextTick } from 'vue';
import { setFormats } from '@/i18n/formats';
import TextField from './TextField.vue';

const formats = (locale: string) =>
    setFormats({ locale, timeZone: 'UTC', datePattern: null });

const render = (props: Record<string, unknown>) => {
    const field = mount(TextField, {
        props: {
            name: 'price',
            label: 'Price',
            errors: {},
            modelValue: '',
            'onUpdate:modelValue': (value: unknown) =>
                field.setProps({ modelValue: value as string }),
            ...props,
        },
    });

    return field;
};

afterEach(() => formats('en-GB'));

describe('a field for a number (staging walk of 0.29.0)', () => {
    it('reads thousands in the format of the person and shows how it read them', async () => {
        formats('bs-BA');
        const field = render({ inputmode: 'decimal' });
        const input = field.find('input');

        await input.setValue('1.250');
        expect(field.props('modelValue')).toBe('1250');
        // Not while the person types.
        expect(input.element.value).toBe('1.250');

        await input.trigger('change');
        expect(input.element.value).toBe('1250');

        await input.setValue('1.250,50');
        expect(field.props('modelValue')).toBe('1250.50');
        await input.trigger('change');
        expect(input.element.value).toBe('1250,50');
    });

    it('shows a stored number as the person writes it, also one set later', async () => {
        formats('bs-BA');
        const field = render({ decimal: true, modelValue: '1250.5000' });

        expect(field.find('input').element.value).toBe('1250,50');
        expect(field.find('input').attributes('inputmode')).toBeUndefined();

        await field.setProps({ modelValue: '80.0000' });
        await nextTick();
        expect(field.find('input').element.value).toBe('80,00');

        await field.setProps({ modelValue: '' });
        expect(field.find('input').element.value).toBe('');
    });

    it('keeps what is no number, for the server to refuse', async () => {
        formats('bs-BA');
        const field = render({ inputmode: 'decimal' });

        await field.find('input').setValue('1,250.50');
        await field.find('input').trigger('change');

        expect(field.props('modelValue')).toBe('1,250.50');
        expect(field.find('input').element.value).toBe('1,250.50');
    });

    it('leaves the text of every other field alone', async () => {
        formats('bs-BA');
        const field = render({ modelValue: '1250.5000' });

        expect(field.find('input').element.value).toBe('1250.5000');
        await field.find('input').setValue('1.250');
        await field.find('input').trigger('change');
        expect(field.props('modelValue')).toBe('1.250');
        expect(field.find('input').element.value).toBe('1.250');
    });
});
