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

// The source of the Community edition has no dialog, so its button is never there.
const dialog =
    Object.keys(
        import.meta.glob(
            '../../../ee/modules/CommandWindow/resources/js/components/AssistantDialog.vue',
        ),
    ).length > 0;

let wrapper: ReturnType<typeof mount>;
const start = (commandWindow: boolean, id = 'u1') => {
    page.now = reactive({
        props: { commandWindow, auth: { user: { id } } },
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
    it.runIf(dialog)(
        'opens and closes with the key, and keeps what was typed',
        async () => {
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
        },
    );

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

    // A page without the button can stand between, such as an error or a shared link (review of 0.30).
    it('forgets it also when the other person comes over a page without the button', () => {
        start(true);
        assistantText.value = 'of the first person';
        wrapper.unmount();
        start(true);
        expect(assistantText.value).toBe('of the first person');
        wrapper.unmount();
        start(true, 'u2');
        expect(assistantText.value).toBe('');
    });
});
