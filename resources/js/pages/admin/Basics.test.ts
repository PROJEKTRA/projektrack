// Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
// SPDX-License-Identifier: AGPL-3.0-only
// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { expect, it } from 'vitest';
import Basics from './Basics.vue';

const field = {
    props: ['name', 'modelValue', 'required'],
    emits: ['update:modelValue'],
    template:
        '<input :name="name" :value="modelValue" :required="required" @input="$emit(\'update:modelValue\', $event.target.value)" />',
};

it.each([
    [null, false],
    ['An invoice was issued', true],
])(
    'offers the day of another VAT status, also before the first document (S-1787)',
    async (country, required) => {
        const page = mount(Basics, {
            shallow: true,
            props: {
                values: {
                    country: 'DE',
                    currency: 'EUR',
                    locale: 'de',
                    timezone: 'Europe/Berlin',
                    vat_status: 'small_business',
                },
                locked: { country, currency: null },
                languages: [],
                timezones: [],
                questions: [
                    {
                        name: 'vat_status',
                        label: 'invoices:settings.vat_status',
                        dated: true,
                        note: null,
                        options: [],
                    },
                ],
                suggestions: {},
            },
            global: {
                mocks: { $t: (key: string) => key },
                stubs: { SelectField: field, TextField: field },
            },
        });

        expect(page.find('[name="vat_status_from"]').exists()).toBe(false);
        await page.get('[name="vat_status"]').setValue('registered');
        const day = page.get('[name="vat_status_from"]');
        expect(day.attributes('required') !== undefined).toBe(required);
    },
);
