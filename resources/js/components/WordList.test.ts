/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import WordList from './WordList.vue';

function list(words: string[] = []) {
    const wrapper = mount(WordList, {
        props: {
            name: 'skills',
            label: 'Skills',
            hint: 'Enter',
            remove: (word: string) => `Remove ${word}`,
            suggestions: ['Laravel', 'Vue'],
            modelValue: words,
            'onUpdate:modelValue': (next: string[]) =>
                wrapper.setProps({ modelValue: next }),
        },
    });

    return wrapper;
}
const words = (wrapper: ReturnType<typeof list>) =>
    wrapper.props('modelValue') as string[];

describe('WordList (S-1813)', () => {
    it('adds words with Enter, a comma and when the field is left, each once', async () => {
        const wrapper = list(['PHP']);
        const field = wrapper.get('input');
        await field.setValue(' Laravel ');
        await field.trigger('keydown.enter');
        await field.setValue('Vue, php');
        await field.setValue('Docker');
        await field.trigger('blur');
        expect(words(wrapper)).toEqual(['PHP', 'Laravel', 'Vue', 'Docker']);
        expect(field.element.value).toBe('');
    });

    it('suggests what is used and not yet in the list, and takes a word out', async () => {
        const wrapper = list(['Vue']);
        expect(
            wrapper.findAll('option').map((o) => o.attributes('value')),
        ).toEqual(['Laravel']);
        await wrapper.get('button[aria-label="Remove Vue"]').trigger('click');
        expect(words(wrapper)).toEqual([]);
    });
});
