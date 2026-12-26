// Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
// Proprietary. Not part of the Community Edition.
// @vitest-environment jsdom
import { shallowMount } from '@vue/test-utils';
import { expect, it, vi } from 'vitest';
import { assistantOpen } from '@/lib/assistant';
import CommandWindow from './CommandWindow.vue';

vi.mock('@/i18n/strings', () => ({ t: (key: string) => key }));
vi.mock('@inertiajs/vue3', () => ({ Head: { render: () => null } }));

it('opens the assistant at the address of before (S-1861)', () => {
    assistantOpen.value = false;
    shallowMount(CommandWindow, {
        global: { mocks: { $t: (key: string) => key } },
    });
    expect(assistantOpen.value).toBe(true);
});
