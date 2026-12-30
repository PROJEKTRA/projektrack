/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { router } from '@inertiajs/vue3';
import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, expect, it, vi } from 'vitest';
import ContactData from './ContactData.vue';

vi.mock('@inertiajs/vue3', async () => ({
    ...(await vi.importActual<Record<string, unknown>>('@inertiajs/vue3')),
    Head: { render: () => null },
}));

afterEach(() => vi.restoreAllMocks());

it('looks an address up without writing it into a page address, and removes what was looked up (S-1783)', async () => {
    const fetched = vi.spyOn(globalThis, 'fetch').mockImplementation(() =>
        Promise.resolve(
            Response.json({
                found: [{ label: 'Quotes', count: 2 }],
                warnings: ['Nobody else gets the invoices'],
            }),
        ),
    );
    const post = vi.spyOn(router, 'post').mockImplementation(() => {});
    const page = mount(ContactData, {
        global: { mocks: { $t: (key: string) => key } },
    });
    expect(page.find('[data-test="remove-contact"]').exists()).toBe(false);
    await page.find('input[name="email"]').setValue('ana@example.test');
    await page.find('form').trigger('submit');
    await flushPromises();
    expect(String(fetched.mock.calls[0][0])).not.toContain('ana');
    expect(page.find('[data-test="contact-found"]').text()).toContain(
        'Quotes2',
    );
    expect(page.text()).toContain('core:privacy.contact.files');
    expect(page.find('[data-test="contact-warning"]').text()).toBe(
        'Nobody else gets the invoices',
    );
    // What was typed since then is not what is removed.
    await page.find('input[name="email"]').setValue('other@example.test');
    await page.find('[data-test="remove-contact"]').trigger('click');
    expect(post.mock.calls[0][1]).toEqual({ email: 'ana@example.test' });
});
