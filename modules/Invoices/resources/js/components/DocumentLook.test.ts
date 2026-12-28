// Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
// SPDX-License-Identifier: AGPL-3.0-only

import { shallowMount } from '@vue/test-utils';
import { expect, it, vi } from 'vitest';
import SelectField from '@/components/SelectField.vue';
import DocumentLook from './DocumentLook.vue';

vi.mock('@/i18n/strings', () => ({ t: (key: string) => key }));

const none = {
    color: null,
    font: null,
    size: null,
    logo_position: null,
    logo_size: null,
};
const mountWith = (same: boolean) =>
    shallowMount(DocumentLook, {
        props: {
            type: 'quotes',
            look: { ...none, same, font: same ? null : 'condensed' },
            invoice: { ...none, font: 'serif' },
            choices: {
                font: ['serif', 'condensed'],
                size: [],
                logo_position: [],
                logo_size: [],
            },
        },
        global: {
            mocks: { $t: (key: string) => key },
            stubs: { LookFields: false },
        },
    });

it('shows no choices while it looks like invoices, and starts an own look from them (S-1704)', async () => {
    const page = mountWith(true);
    expect(page.findAllComponents(SelectField)).toHaveLength(0);

    await page.get('[data-test="look-same"]').setValue(false);

    const fields = page.findAllComponents(SelectField);
    expect(fields.map((f) => f.props('name'))).toEqual([
        'font',
        'size',
        'logo_position',
        'logo_size',
    ]);
    expect(fields[0].props('modelValue')).toBe('serif');
});

it('shows the own look it has (S-1704)', () => {
    expect(
        mountWith(false).findAllComponents(SelectField)[0].props('modelValue'),
    ).toBe('condensed');
});

it('has an own header and footer text only in an own look, empty until written (S-1704)', async () => {
    const page = mountWith(true);
    expect(page.find('textarea').exists()).toBe(false);

    await page.get('[data-test="look-same"]').setValue(false);

    // Not copied from invoices: left empty they keep following them.
    for (const id of ['header_line-quotes', 'footer_line-quotes']) {
        const field = page.get<HTMLTextAreaElement>(`textarea#${id}`);
        expect(field.element.value).toBe('');
        expect(field.attributes('maxlength')).toBe('200');
    }
});

it('starts an own look from the invoice look as it is now, after that was changed', async () => {
    const page = mountWith(true);
    await page.setProps({ invoice: { ...none, font: 'condensed' } });
    await page.get('[data-test="look-same"]').setValue(false);

    expect(page.findAllComponents(SelectField)[0].props('modelValue')).toBe(
        'condensed',
    );
});
