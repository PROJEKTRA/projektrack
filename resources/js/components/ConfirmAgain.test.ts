// Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
// SPDX-License-Identifier: AGPL-3.0-only

import { flushPromises, mount, shallowMount } from '@vue/test-utils';
import { beforeEach, expect, it, vi } from 'vitest';
import { Dialog } from '@/components/ui/dialog';
import FormDialog from '@/components/FormDialog.vue';
import InputError from '@/components/InputError.vue';
import { Input } from '@/components/ui/input';
import { requestJson } from '@/lib/requestJson';
import ConfirmAgain from './ConfirmAgain.vue';

type Refusal = { detail: { errors: Record<string, string> } };

const inertia = vi.hoisted(() => ({
    listener: null as null | ((event: Refusal) => void),
    stop: vi.fn(),
    user: { two_factor_confirmed_at: '2026-01-01' as string | null },
}));

vi.mock('@inertiajs/vue3', () => ({
    usePage: () => ({ props: { auth: { user: inertia.user } } }),
    router: {
        on: (_: string, listener: (event: Refusal) => void) => {
            inertia.listener = listener;

            return inertia.stop;
        },
    },
}));
vi.mock('@/lib/requestJson', () => ({ requestJson: vi.fn() }));

const mountIt = () =>
    shallowMount(ConfirmAgain, {
        global: {
            mocks: { $t: (key: string) => key },
            renderStubDefaultSlot: true,
        },
    });
const refuse = (errors: Record<string, string>) =>
    inertia.listener?.({ detail: { errors } });

beforeEach(() => vi.mocked(requestJson).mockReset());

it('opens only for the question of a sensitive action', async () => {
    const page = mountIt();
    refuse({ name: 'Required' });
    await flushPromises();
    expect(page.findComponent(Dialog).exists()).toBe(false);

    refuse({ confirmation: 'Confirm' });
    await flushPromises();
    expect(page.findComponent(Dialog).props('open')).toBe(true);
});

it('confirms with what was typed and closes; a refusal stays open', async () => {
    const page = mountIt();
    refuse({ confirmation: 'Confirm' });
    await flushPromises();
    page.findComponent(Input).vm.$emit('update:modelValue', '123456');

    vi.mocked(requestJson).mockResolvedValueOnce({
        ok: false,
        message: 'Used',
    });
    await page.find('form').trigger('submit');
    await flushPromises();
    expect(page.findComponent(Dialog).props('open')).toBe(true);

    vi.mocked(requestJson).mockResolvedValueOnce({ ok: true, data: '' });
    await page.find('form').trigger('submit');
    await flushPromises();
    expect(vi.mocked(requestJson).mock.lastCall?.[2]).toEqual({
        password: '123456',
    });
    expect(page.findComponent(Dialog).exists()).toBe(false);
});

it('posts back what it was asked for', async () => {
    const page = mountIt();
    refuse({ confirmation: 'Confirm', confirmation_for: 'users' });
    await flushPromises();
    page.findComponent(Input).vm.$emit('update:modelValue', '123456');

    vi.mocked(requestJson).mockResolvedValueOnce({ ok: true, data: '' });
    await page.find('form').trigger('submit');
    await flushPromises();
    expect(vi.mocked(requestJson).mock.lastCall?.[2]).toEqual({
        password: '123456',
        subject: 'users',
    });
});

it('stops listening when the layout goes away', () => {
    mountIt().unmount();
    expect(inertia.stop).toHaveBeenCalled();
});

it('announces a wrong code and links it to the field', async () => {
    const page = mountIt();
    refuse({ confirmation: 'Confirm' });
    await flushPromises();
    expect(page.findComponent(Input).attributes('aria-invalid')).not.toBe(
        'true',
    );

    vi.mocked(requestJson).mockResolvedValueOnce({
        ok: false,
        message: 'Used',
    });
    await page.find('form').trigger('submit');
    await flushPromises();
    expect(page.findComponent(Input).attributes('aria-invalid')).toBe('true');
    expect(page.findComponent(InputError).attributes('role')).toBe('alert');
});

it('stands above a form of a page that was opened later', async () => {
    const options = {
        attachTo: document.body,
        global: { mocks: { $t: (key: string) => key } },
    };
    mount(ConfirmAgain, options);
    const form = mount(FormDialog, {
        ...options,
        props: { open: false, title: 'Copy', save: 'Save', processing: false },
    });
    await form.setProps({ open: true });
    refuse({ confirmation: 'Confirm' });
    await flushPromises();

    const windows = [...document.querySelectorAll('[role="dialog"]')];
    expect(windows).toHaveLength(2);
    expect(windows[1].getAttribute('data-test')).toBe('confirm-again');
});
