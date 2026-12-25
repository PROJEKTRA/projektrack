// Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
// SPDX-License-Identifier: AGPL-3.0-only

import { flushPromises, mount } from '@vue/test-utils';
import { beforeEach, expect, it, vi } from 'vitest';
import { requestJson } from '@/lib/requestJson';
import PasskeyButton from './PasskeyButton.vue';

vi.mock('@/lib/requestJson', () => ({ requestJson: vi.fn() }));

const get = vi.fn();

/** The browser as far as it matters here: one that can do it by itself. */
class FakeCredential {
    static parseCreationOptionsFromJSON = (options: unknown) => options;
    static parseRequestOptionsFromJSON = (options: unknown) => options;
    toJSON() {
        return { id: 'answer' };
    }
}

const mountIt = (props: object = {}) =>
    mount(PasskeyButton, {
        props: { question: '/question', label: 'Passkey', ...props },
        global: { mocks: { $t: (key: string) => key } },
    });
const answers = (data: object) =>
    vi.mocked(requestJson).mockResolvedValue({ ok: true, data } as never);

beforeEach(() => {
    vi.mocked(requestJson).mockReset();
    get.mockReset();
    vi.stubGlobal('PublicKeyCredential', FakeCredential);
    vi.stubGlobal('navigator', { credentials: { get } });
});

it('offers nothing in a browser that cannot do it (S-1802)', async () => {
    vi.stubGlobal('PublicKeyCredential', undefined);
    const page = mountIt();
    await flushPromises();
    expect(page.find('button').exists()).toBe(false);
});

it.each(['192.168.1.20', '[::1]'])(
    'offers nothing at an address of numbers, where every device refuses (%s)',
    async (hostname) => {
        vi.stubGlobal('location', { hostname });
        const page = mountIt();
        await flushPromises();
        expect(page.find('button').exists()).toBe(false);
        vi.unstubAllGlobals();
    },
);

it('offers a confirmation only to somebody with a passkey (S-1802)', async () => {
    answers({ allowCredentials: [] });
    const without = mountIt({ known: true });
    await flushPromises();
    expect(without.find('button').exists()).toBe(false);

    answers({ allowCredentials: [{ id: 'x' }] });
    const having = mountIt({ known: true });
    await flushPromises();
    expect(having.find('button').exists()).toBe(true);
});

it('gives the answer of the device on, and says so when there is none (S-1802)', async () => {
    answers({ challenge: 'c' });
    const page = mountIt();
    await flushPromises();
    get.mockRejectedValueOnce(new Error('closed'));
    await page.find('button').trigger('click');
    await flushPromises();
    expect(page.emitted('answer')).toBeUndefined();
    expect(page.text()).toContain('core:passkeys.no_answer');

    get.mockResolvedValueOnce(new FakeCredential());
    await page.find('button').trigger('click');
    await flushPromises();
    expect(page.emitted('answer')).toEqual([[{ id: 'answer' }]]);
    expect(page.text()).not.toContain('core:passkeys.no_answer');
});
