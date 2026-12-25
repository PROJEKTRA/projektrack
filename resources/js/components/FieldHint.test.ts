// Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
// SPDX-License-Identifier: AGPL-3.0-only

import { mount } from '@vue/test-utils';
import { expect, it, vi } from 'vitest';
import SelectField from './SelectField.vue';
import TextField from './TextField.vue';

const global = { mocks: { $t: (key: string) => key } };
const usual = { name: 'x', label: 'Rounding', errors: {}, modelValue: '' };

it('reads the hint with the field and opens it by a sign beside the label (S-1815)', async () => {
    for (const field of [
        mount(TextField, {
            props: { ...usual, hint: 'With 15, 50 are 60.' },
            global,
            attachTo: document.body,
        }),
        mount(SelectField, {
            props: { ...usual, options: [], hint: 'With 15, 50 are 60.' },
            global,
            attachTo: document.body,
        }),
    ]) {
        const id = field
            .get('input, select')
            .attributes('aria-describedby') as string;
        expect(document.getElementById(id)?.textContent).toBe(
            'With 15, 50 are 60.',
        );
        await field.get('[data-test="hint"]').trigger('click');
        const text = await vi.waitFor(() => {
            const found = document.querySelector('[data-test="hint-text"]');
            expect(found?.textContent).toContain('With 15, 50 are 60.');

            return found;
        });
        text?.dispatchEvent(
            new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }),
        );
        await vi.waitFor(() =>
            expect(
                document.querySelector('[data-test="hint-text"]'),
            ).toBeNull(),
        );
        field.unmount();
    }
});

it('leaves a field without a hint as it was', () => {
    const field = mount(TextField, { props: usual, global });
    expect(field.find('[data-test="hint"]').exists()).toBe(false);
    expect(field.get('input').attributes('aria-describedby')).toBeUndefined();
});
