// Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
// SPDX-License-Identifier: AGPL-3.0-only

import { mount } from '@vue/test-utils';
import { expect, it, vi } from 'vitest';
import QuoteFiles from './QuoteFiles.vue';

const sent = vi.hoisted(() => vi.fn());
vi.mock('@inertiajs/vue3', async () => {
    const { reactive } = await import('vue');

    return {
        useForm: (data: object) => {
            const form: Record<string, unknown> = reactive({
                ...data,
                errors: {},
                processing: false,
                clearErrors: () => {},
                put: (url: string) => sent('put', url, form.files),
                delete: (url: string) => sent('delete', url),
                post: (url: string) => sent('post', url),
            });

            return form;
        },
    };
});

const file = (id: string, infected = false) => ({
    id,
    name: `${id}.pdf`,
    bytes: 1500,
    infected,
});
const show = (draft: boolean, files = [file('a'), file('b')]) =>
    mount(QuoteFiles, {
        props: { quoteId: 'q1', files, draft, next: !draft },
        global: { mocks: { $t: (key: string) => key } },
    });

it('sends the whole new order when a file is moved', async () => {
    const page = show(true);
    expect(
        page.get('[data-test="file-up-0"]').attributes('disabled'),
    ).toBeDefined();
    await page.get('[data-test="file-up-1"]').trigger('click');
    expect(sent).toHaveBeenLastCalledWith('put', '/quotes/q1/attachments', [
        'b',
        'a',
    ]);
});

it('offers no change after sending, and no download of a locked file', () => {
    const page = show(false, [file('a'), file('b', true)]);
    expect(page.find('[data-test="add-file"]').exists()).toBe(false);
    expect(page.find('[data-test="file-remove-0"]').exists()).toBe(false);
    expect(page.findAll('a').map((a) => a.text())).toEqual(['a.pdf']);
    expect(page.text()).toContain('quotes:files.infected');
    expect(page.text()).toContain('quotes:files.next_version');
});
