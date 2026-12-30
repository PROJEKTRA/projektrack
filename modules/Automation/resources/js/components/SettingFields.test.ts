/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { mount } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { reactive } from 'vue';
import { formatsMeta, setFormats } from '@/i18n/formats';
import SettingFields from './SettingFields.vue';

vi.mock('@/i18n/strings', () => ({ t: (key: string) => key }));

const usual = formatsMeta();
afterEach(() => setFormats(usual));

/** The price of an invoice step as the page of a rule shows it. */
function price(kept: string, locale: string, error?: string) {
    setFormats({ ...usual, locale });
    const values = reactive<Record<string, unknown>>({ price: kept });
    const w = mount(SettingFields, {
        props: {
            settings: [
                { key: 'price', label: 'p', kind: 'amount', required: true },
            ],
            path: 'steps.0.settings',
            errors: { 'steps.0.settings.price': error },
            trigger: {
                key: 'x',
                label: 'x',
                items: null,
                settings: [],
                fields: [],
                values: [],
                words: [{ value: 'hook.title', text: 'Title' }],
            },
            actions: [],
            modelValue: values,
        },
        global: { mocks: { $t: (key: string) => key } },
    });
    const input = w.find<HTMLInputElement>('input');

    return { w, values, input };
}

describe('the price in a rule (S-1944)', () => {
    it('is kept with a point and shown again as typed in Bosnian formats', async () => {
        const { values, input } = price('', 'bs');
        await input.setValue('1.500,00');
        await input.trigger('change');
        expect(values.price).toBe('1500.00');
        expect(input.element.value).toBe('1.500,00');
        expect(price('1500.00', 'bs').input.element.value).toBe('1.500,00');
        expect(price('1500.00', 'en').input.element.value).toBe('1,500.00');
    });

    it('stays as it was read when its step moves and the field is made anew', async () => {
        const { values, input } = price('', 'bs');
        await input.setValue('1,500');
        await input.trigger('change');
        expect(values.price).toBe('1.500');
        const again = price(String(values.price), 'bs');
        expect(again.values.price).toBe('1.500');
        expect(again.input.element.value).toBe('1,500');
    });

    it('keeps three digits after the point in English formats, so that the server refuses them', async () => {
        const { values, input } = price('', 'en');
        await input.setValue('1.500');
        await input.trigger('change');
        expect(values.price).toBe('1.500');
        expect(input.element.value).toBe('1.500');
    });

    it('reads a price from before in the format of the person who opens it, so that saving is enough', () => {
        expect(price('1.500,00', 'bs').values.price).toBe('1500.00');
        expect(price('1500,5', 'bs').values.price).toBe('1500.5');
        expect(price('1.500,00', 'en').values.price).toBe('1.500,00');
    });

    it('says once that the price cannot be read, and still takes words', async () => {
        const { w, values } = price('', 'bs', 'unread');
        expect(w.text().match(/unread/g)).toHaveLength(1);
        await w.find('button').trigger('click');
        expect(values.price).toBe('{{hook.title}}');
    });

    it('names the currency of the chosen customer beside the price', async () => {
        const values = reactive<Record<string, unknown>>({
            customer: 'a',
            price: '',
        });
        const w = mount(SettingFields, {
            props: {
                settings: [
                    {
                        key: 'customer',
                        label: 'c',
                        kind: 'choice',
                        required: true,
                        options: [
                            { value: 'a', text: 'A', currency: 'JPY' },
                            { value: 'b', text: 'B', currency: 'KWD' },
                        ],
                    },
                    {
                        key: 'price',
                        label: 'p',
                        kind: 'amount',
                        required: true,
                        currency_of: 'customer',
                    },
                ],
                path: 's',
                errors: {},
                trigger: {
                    key: 'x',
                    label: 'x',
                    items: null,
                    settings: [],
                    fields: [],
                    values: [],
                    words: [],
                },
                actions: [],
                modelValue: values,
            },
            global: { mocks: { $t: (key: string) => key } },
        });
        expect(w.text()).toContain('p (JPY)');
        await w.find('select').setValue('b');
        expect(w.text()).toContain('p (KWD)');
    });
});

describe('a list of entries in a step (S-1909)', () => {
    function steps(more: unknown[]) {
        const values = reactive<Record<string, unknown>>({ more });
        const w = mount(SettingFields, {
            props: {
                settings: [
                    {
                        key: 'more',
                        label: 'more',
                        kind: 'list',
                        required: false,
                        max: 2,
                        each: [
                            {
                                key: 'asks',
                                label: 'asks',
                                kind: 'choice',
                                required: false,
                                none: 'team',
                                options: [
                                    { value: 'customer', text: 'Customer' },
                                ],
                            },
                            {
                                key: 'to',
                                label: 'to',
                                kind: 'text',
                                required: true,
                                when: ['asks', ['customer']],
                            },
                        ],
                    },
                ],
                path: 'steps.0.settings',
                errors: { 'steps.0.settings.more.0.to': 'Missing' },
                trigger: {
                    key: 'x',
                    label: 'x',
                    items: null,
                    settings: [],
                    fields: [],
                    values: [],
                    words: [],
                },
                actions: [],
                modelValue: values,
            },
            global: { mocks: { $t: (key: string) => key } },
        });

        return { w, values };
    }

    it('adds entries up to the most there can be, and takes one away', async () => {
        const { w, values } = steps([]);
        await w.find('[data-test="add-entry"]').trigger('click');
        await w.find('[data-test="add-entry"]').trigger('click');
        expect(values.more).toEqual([
            { asks: '', to: '' },
            { asks: '', to: '' },
        ]);
        expect(w.find('[data-test="add-entry"]').exists()).toBe(false);
        await w.find('[aria-label="automation:remove_entry"]').trigger('click');
        expect(values.more).toHaveLength(1);
    });

    it('shows a field only with the choice it belongs to, and its error in its place', async () => {
        const { w } = steps([{ asks: '', to: '' }]);
        expect(w.find('textarea').exists()).toBe(false);
        expect(w.text()).toContain('team');
        expect(
            steps([{ asks: 'customer', to: '' }])
                .w.find('[data-test="entry"]')
                .text(),
        ).toContain('Missing');
    });
});

it('says where the title of a task goes into a text that it can hold words of a customer (S-1982)', () => {
    const shown = (name: string) =>
        mount(SettingFields, {
            props: {
                settings: [
                    { key: 'name', label: 'n', kind: 'text', required: true },
                ],
                path: 'steps.0.settings',
                errors: {},
                trigger: {
                    key: 'x',
                    label: 'x',
                    items: null,
                    settings: [],
                    fields: [],
                    values: [],
                    words: [],
                },
                actions: [],
                modelValue: { name },
            },
            global: { mocks: { $t: (key: string) => key } },
        }).text();
    expect(shown('New: {{task.title}}')).toContain('automation:words_customer');
    expect(shown('New: {{task.key}}')).not.toContain('words_customer');
});
