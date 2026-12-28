// Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
// SPDX-License-Identifier: AGPL-3.0-only

import { mount } from '@vue/test-utils';
import { expect, it, vi } from 'vitest';
import SelectField from '@/components/SelectField.vue';
import LookChoice from './LookChoice.vue';

const { put } = vi.hoisted(() => ({ put: vi.fn() }));

vi.mock('@/i18n/strings', () => ({
    t: (key: string, values?: { name: string }) =>
        values ? `${key}:${values.name}` : key,
}));
vi.mock('@inertiajs/vue3', async () => {
    const { reactive } = await import('vue');

    return {
        useForm: (data: { look: string }) => {
            let shape = (values: { look: string }): object => values;
            const form = reactive({
                ...data,
                errors: {},
                processing: false,
                isDirty: true,
                defaults: () => {},
                transform: (with_: typeof shape) => {
                    shape = with_;

                    return form;
                },
                put: (url: string) => put(url, shape(form)),
            });

            return form;
        },
    };
});

const page = (follows: string | null, value = '') =>
    mount(LookChoice, {
        props: {
            look: {
                value,
                follows,
                url: '/invoices/i1/look',
                options: [{ value: 'a1', text: 'Studio' }],
            },
        },
        global: { mocks: { $t: (key: string) => key } },
    });

it('names what counts without a choice: the look of the customer, else of the company (S-1853)', () => {
    const first = (follows: string | null) =>
        page(follows).findComponent(SelectField).props('options')[0].text;
    expect(first('Other')).toBe('core:look.as_customer:Other');
    expect(first(null)).toBe('core:look.as_company');
});

it('sends the chosen look, and none as null (S-1853)', async () => {
    const w = page(null, 'a1');
    await w.get('form').trigger('submit');
    expect(put).toHaveBeenLastCalledWith('/invoices/i1/look', { look: 'a1' });
    await w.get('select[name="look"]').setValue('');
    await w.get('form').trigger('submit');
    expect(put).toHaveBeenLastCalledWith('/invoices/i1/look', { look: null });
});
