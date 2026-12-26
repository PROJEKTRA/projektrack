/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { shallowMount } from '@vue/test-utils';
import { beforeEach, expect, it, vi } from 'vitest';
import Categories from './Categories.vue';

type Sent = { categories: Record<string, unknown>[] };
const sent = vi.hoisted(() => [] as unknown[]);

vi.mock('@/i18n/strings', () => ({ t: (key: string) => key }));
vi.mock('@inertiajs/vue3', async () => {
    const { reactive } = await import('vue');

    return {
        Head: { render: () => null },
        useForm: (values: Record<string, unknown>) => {
            let shape = (data: unknown) => data;
            const form: Record<string, unknown> = reactive({
                ...values,
                errors: {},
                transform: (fn: typeof shape) => {
                    shape = fn;

                    return form;
                },
                put: (_: string, options: { preserveState: string }) =>
                    sent.push(shape(form), options.preserveState),
            });

            return form;
        },
    };
});

const category = (key: string, text: string | null) => ({
    key,
    name: text === null ? 'Training' : null,
    names: {},
    hidden: false,
    rate_class: 'standard',
    text,
});

beforeEach(() => {
    sent.length = 0;
});

// S-1829: a category is named by its key; one without a key is new, so the page is built anew after saving.
it('sends keys, an empty name as none, and a new category without a key', async () => {
    const w = shallowMount(Categories, {
        props: {
            categories: [
                category('consulting', 'Consulting'),
                category('own1', null),
            ],
            classes: ['standard', 'reduced'],
            languages: [{ value: 'bs', label: 'Bosanski' }],
            max: 3,
        },
        global: {
            mocks: { $t: (key: string) => key },
            renderStubDefaultSlot: true,
        },
    });
    expect(w.findAll('[data-test="service-category"]')).toHaveLength(2);
    await w.find('[data-test="add-category"]').trigger('click');
    expect(w.findAll('[data-test="service-category"]')).toHaveLength(3);
    await w.find('form').trigger('submit');

    const { categories } = sent[0] as Sent;
    expect(categories.map((c) => [c.key, c.name])).toEqual([
        ['consulting', null],
        ['own1', 'Training'],
        [null, null],
    ]);
    expect(categories[0]).not.toHaveProperty('text');
    expect(sent[1]).toBe('errors');
});
