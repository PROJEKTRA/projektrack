// Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
// SPDX-License-Identifier: AGPL-3.0-only

import { shallowMount } from '@vue/test-utils';
import { expect, it, vi } from 'vitest';
import { reactive } from 'vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import Settings from './Settings.vue';

vi.mock('@/i18n/strings', () => ({ t: (key: string) => key }));
// A save that succeeds at once.
vi.mock('@inertiajs/vue3', () => ({
    Head: { template: '<div />' },
    useForm: (data: Record<string, unknown>) =>
        reactive({
            ...data,
            errors: {},
            processing: false,
            put: (_url: string, options: { onSuccess: () => void }) =>
                options.onSuccess(),
        }),
}));

// S-1708: a stored secret is not a field until somebody asks to replace it.
it('shows whether a secret is set and opens an input only on Replace', async () => {
    const field = {
        name: 'api_key',
        type: 'string' as const,
        label: 'Key',
        help: null,
        nullable: true,
        nullLabel: null,
        value: null,
        secret: true,
        isSet: true,
        minimum: null,
        maximum: null,
        maxLength: null,
        options: null,
        blocked: null,
    };
    const page = shallowMount(Settings, {
        props: {
            groups: [{ component: 'core', title: 'General', fields: [field] }],
        },
        global: {
            mocks: { $t: (key: string) => key },
            renderStubDefaultSlot: true,
        },
    });

    expect(page.findComponent(Input).exists()).toBe(false);
    expect(page.text()).toContain('core:admin_settings.secret_is_set');

    page.findAllComponents(Button)
        .find((b) => b.attributes('data-test') === 'replace-core-api_key')!
        .vm.$emit('click');
    await page.vm.$nextTick();

    expect(page.findComponent(Input).attributes('type')).toBe('password');

    page.findComponent(Input).vm.$emit('update:modelValue', 'synthetic');
    await page.find('form').trigger('submit');

    // Saved: the input is gone and the typed value with it.
    expect(page.findComponent(Input).exists()).toBe(false);
    page.findAllComponents(Button)
        .find((b) => b.attributes('data-test') === 'replace-core-api_key')!
        .vm.$emit('click');
    await page.vm.$nextTick();

    expect(page.findComponent(Input).props('modelValue')).toBe('');
});
