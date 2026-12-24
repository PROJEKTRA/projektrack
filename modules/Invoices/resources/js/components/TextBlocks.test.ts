/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { router } from '@inertiajs/vue3';
import TextBlocks from './TextBlocks.vue';

vi.mock('@inertiajs/vue3', () => ({
    router: { post: vi.fn(), put: vi.fn(), delete: vi.fn() },
}));
vi.mock('@/actions/Modules/Invoices/Http/TextBlockController', () => ({
    default: {
        store: { url: () => '/invoices/text-blocks' },
        update: { url: (id: string) => `/invoices/text-blocks/${id}` },
        destroy: { url: (id: string) => `/invoices/text-blocks/${id}` },
    },
}));

const blocks = [
    {
        id: 'a',
        kind: 'closing',
        locale: 'en',
        name: 'Thanks',
        body: 'Thank you.',
    },
    { id: 'b', kind: 'intro', locale: 'en', name: 'Welcome', body: 'Welcome.' },
];

describe('TextBlocks', () => {
    it('copies the chosen block of its kind into the text', async () => {
        const wrapper = mount(TextBlocks, {
            props: { blocks, kind: 'closing', locale: 'en', modelValue: '' },
            global: { mocks: { $t: (key: string) => key } },
        });

        const options = wrapper.findAll('select option').map((o) => o.text());
        expect(options).toEqual(['', 'Thanks']);
        await wrapper.find('select').setValue('a');

        expect(wrapper.emitted('update:modelValue')?.[0]).toEqual([
            'Thank you.',
        ]);
    });

    it('offers saving only when there is a text', async () => {
        const wrapper = mount(TextBlocks, {
            props: { blocks: [], kind: 'intro', locale: 'en', modelValue: '' },
            global: { mocks: { $t: (key: string) => key } },
        });

        expect(
            wrapper
                .find('[data-test="block-save-intro"]')
                .attributes('disabled'),
        ).toBeDefined();
        await wrapper.setProps({ modelValue: 'Hello' });
        expect(
            wrapper
                .find('[data-test="block-save-intro"]')
                .attributes('disabled'),
        ).toBeUndefined();
    });
    it('saves the block on Enter in its name, not the form around it (review)', async () => {
        const wrapper = mount(TextBlocks, {
            props: {
                blocks: [],
                kind: 'intro',
                locale: 'en',
                modelValue: 'Hello',
            },
            global: { mocks: { $t: (key: string) => key } },
        });
        await wrapper.find('[data-test="block-save-intro"]').trigger('click');
        const input = wrapper.find('input[name="name"]');
        await input.setValue('Greeting');

        const enter = new KeyboardEvent('keydown', {
            key: 'Enter',
            bubbles: true,
            cancelable: true,
        });
        input.element.dispatchEvent(enter);

        expect(enter.defaultPrevented).toBe(true);
        expect(router.post).toHaveBeenCalledOnce();
    });

    // Escape on the editor page leaves it; in the name field it only closes the field.
    it('closes the name field on Escape and keeps the key to itself', async () => {
        const outside = vi.fn();
        const wrapper = mount(TextBlocks, {
            props: { blocks: [], kind: 'intro', locale: 'en', modelValue: 'x' },
            global: { mocks: { $t: (key: string) => key } },
            attachTo: document.body,
        });
        document.body.addEventListener('keydown', outside);
        await wrapper.get('[data-test="block-save-intro"]').trigger('click');

        await wrapper.get('input').trigger('keydown', { key: 'Escape' });

        expect(wrapper.find('input').exists()).toBe(false);
        expect(outside).not.toHaveBeenCalled();
        document.body.removeEventListener('keydown', outside);
        wrapper.unmount();
    });

    it('renames and edits a saved block', async () => {
        const wrapper = mount(TextBlocks, {
            props: { blocks, kind: 'closing', locale: 'en', modelValue: '' },
            global: { mocks: { $t: (key: string) => key } },
        });
        await wrapper.get('[data-test="block-edit-a"]').trigger('click');
        const input = wrapper.get('input[name="name"]');
        expect((input.element as HTMLInputElement).value).toBe('Thanks');
        await input.setValue('Many thanks');
        await wrapper.get('textarea').setValue('Many thanks.');
        await wrapper.get('[data-test="block-update"]').trigger('click');

        expect(router.put).toHaveBeenCalledWith(
            '/invoices/text-blocks/a',
            { name: 'Many thanks', body: 'Many thanks.' },
            expect.anything(),
        );
    });
});
