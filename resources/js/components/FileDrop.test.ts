// Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
// SPDX-License-Identifier: AGPL-3.0-only
// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { expect, it } from 'vitest';
import FileDrop from './FileDrop.vue';

const file = new File(['x'], 'receipt.pdf', { type: 'application/pdf' });

it('takes a file that is chosen or dropped and names it (S-1742)', async () => {
    const page = mount(FileDrop, {
        props: {
            modelValue: null,
            name: 'receipt',
            label: 'Receipt',
            help: 'PDF up to 10 MB',
            accept: 'application/pdf',
            'onUpdate:modelValue': (value: File | null) =>
                page.setProps({ modelValue: value }),
        },
        global: { mocks: { $t: (key: string) => key } },
    });

    expect(page.get('input[type="file"]').attributes('accept')).toBe(
        'application/pdf',
    );
    expect(page.text()).toContain('PDF up to 10 MB');

    await page
        .get('[data-test="file-drop"]')
        .trigger('drop', { dataTransfer: { files: [file] } });
    expect(page.props('modelValue')).toBe(file);
    expect(page.text()).toContain('receipt.pdf');
});

it('takes the same file again after it was corrected (S-1753)', async () => {
    const page = mount(FileDrop, {
        props: {
            modelValue: file,
            name: 'f',
            label: 'F',
            help: '',
            accept: '',
        },
        global: { mocks: { $t: (key: string) => key } },
    });
    const input = page.get('input[type="file"]');
    // A browser fires no change when the value stays the same.
    Object.defineProperty(input.element, 'value', {
        value: 'C:\\fakepath\\clients.csv',
        writable: true,
    });

    await input.trigger('click');

    expect((input.element as HTMLInputElement).value).toBe('');
    expect(page.emitted('update:modelValue')).toBeUndefined();
});
