// Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
// SPDX-License-Identifier: AGPL-3.0-only
// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { nextTick, reactive } from 'vue';
import { assistantOpen, assistantText, forgetAssistant } from '@/lib/assistant';
import AssistantButton from './AssistantButton.vue';

const page = vi.hoisted(() => ({
    now: null as unknown as {
        props: {
            commandWindow: boolean;
            auth: { user: { id: string } | null };
        };
    },
}));
vi.mock('@inertiajs/vue3', () => ({ usePage: () => page.now }));

let wrapper: ReturnType<typeof mount>;
const start = (commandWindow: boolean) => {
    page.now = reactive({
        props: { commandWindow, auth: { user: { id: 'u1' } } },
    });
    wrapper = mount(AssistantButton, {
        shallow: true,
        global: {
            mocks: { $t: (key: string) => key },
            renderStubDefaultSlot: true,
        },
    });
};
const press = async (init: KeyboardEventInit) => {
    const event = new KeyboardEvent('keydown', { ...init, cancelable: true });
    window.dispatchEvent(event);
    await nextTick();

    return event.defaultPrevented;
};

afterEach(() => {
    wrapper.unmount();
    forgetAssistant();
});

describe('the button of the assistant (S-1861)', () => {
    it('opens and closes with the key, and keeps what was typed', async () => {
        start(true);
        assistantText.value = 'new';
        expect(await press({ key: 'j', ctrlKey: true })).toBe(true);
        expect(assistantOpen.value).toBe(true);
        await press({ key: 'J', metaKey: true });
        expect([assistantOpen.value, assistantText.value]).toEqual([
            false,
            'new',
        ]);
        expect(await press({ key: 'j' })).toBe(false);
    });

    it('is not there without the right or without AI', async () => {
        start(false);
        expect(wrapper.find('[data-test="assistant"]').exists()).toBe(false);
        expect(await press({ key: 'j', ctrlKey: true })).toBe(false);
        expect(assistantOpen.value).toBe(false);
    });

    it('forgets the talk when somebody else is signed in', async () => {
        start(true);
        assistantText.value = 'of the first person';
        page.now.props.auth.user = { id: 'u2' };
        await nextTick();
        expect(assistantText.value).toBe('');
    });
});
