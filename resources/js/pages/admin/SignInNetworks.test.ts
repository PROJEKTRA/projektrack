/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { flushPromises, mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import SignInNetworks from './SignInNetworks.vue';

const { put } = vi.hoisted(() => ({ put: vi.fn() }));

vi.mock('@inertiajs/vue3', async () => {
    const { reactive } = await import('vue');

    return {
        Head: { render: () => null },
        useForm: (data: object) =>
            reactive({ ...data, errors: {}, processing: false, put }),
    };
});

const page = (props: object = {}) =>
    mount(SignInNetworks, {
        props: {
            networks: [],
            own: '203.0.113.7',
            hidden: false,
            off: false,
            ...props,
        },
        global: { mocks: { $t: (key: string) => key } },
    });

describe('Networks for signing in', () => {
    it('starts with the own address, so that nobody locks themselves out', async () => {
        const shown = page();
        expect(shown.get('[data-test="own"]').text()).toContain('203.0.113.7');
        expect(shown.find('[data-test="everywhere"]').exists()).toBe(true);
        await shown.get('[data-test="add"]').trigger('click');
        await flushPromises();
        const field = shown.get<HTMLInputElement>(
            'input[name="networks.0.network"]',
        );
        expect(field.element.value).toBe('203.0.113.7');
        await shown.get('[data-test="add"]').trigger('click');
        await flushPromises();
        expect(
            shown.get<HTMLInputElement>('input[name="networks.1.network"]')
                .element.value,
        ).toBe('');
        await shown.get('form').trigger('submit');
        expect(put).toHaveBeenCalledTimes(1);
    });

    it('says when a proxy hides the addresses, and when the operator switched it off', () => {
        const shown = page({ hidden: true, off: true });
        expect(shown.get('[data-test="hidden"]').text()).toContain(
            'core:sign_in_networks.proxy',
        );
        expect(shown.find('[data-test="off"]').exists()).toBe(true);
    });
});
