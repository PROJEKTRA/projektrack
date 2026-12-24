// Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
// SPDX-License-Identifier: AGPL-3.0-only

import { router } from '@inertiajs/vue3';
import { mount } from '@vue/test-utils';
import { afterEach, expect, it, vi } from 'vitest';
import DraftEditor from './DraftEditor.vue';

vi.mock('@/i18n/strings', () => ({ t: (key: string) => key }));
vi.mock('@/routes', () => ({ logout: { url: () => '/logout' } }));

afterEach(() => vi.restoreAllMocks());

type Before = (event: unknown) => void;

function open(dirty: boolean, finish = true) {
    let before: Before = () => {};
    const stop = vi.fn();
    vi.spyOn(router, 'on').mockImplementation(((_: string, run: Before) => {
        before = run;

        return stop;
    }) as never);
    const page = mount(DraftEditor, {
        props: {
            title: 'Draft',
            steps: ['Edit', 'Preview'],
            processing: false,
            finish,
            unsaved: () => dirty,
        },
        slots: { default: '<input name="service_from" />' },
        global: { mocks: { $t: (key: string) => key } },
    });
    /** Whether a visit of the app is held back. */
    const visit = (more: Record<string, unknown> = {}) => {
        const preventDefault = vi.fn();
        before({
            preventDefault,
            detail: {
                visit: {
                    prefetch: false,
                    preserveState: false,
                    url: new URL('https://app.example/invoices'),
                    ...more,
                },
            },
        });

        return preventDefault.mock.calls.length > 0;
    };
    const closes = () => page.emitted('close')?.length ?? 0;
    const unload = () => {
        const event = new Event('beforeunload', { cancelable: true });
        window.dispatchEvent(event);

        return event.defaultPrevented;
    };

    return { page, visit, closes, unload, stop };
}

it('leaves without a question while nothing was typed', async () => {
    const ask = vi.spyOn(window, 'confirm');
    const { page, visit, closes, unload } = open(false);

    await page.find('[data-test="editor-back"]').trigger('click');
    await page.find('form').trigger('keydown.esc');

    expect(closes()).toBe(2);
    expect(visit()).toBe(false);
    expect(unload()).toBe(false);
    expect(ask).not.toHaveBeenCalled();
    page.unmount();
});

it('asks before what was typed is lost, on every way out (S-1742)', async () => {
    const ask = vi.spyOn(window, 'confirm').mockReturnValue(false);
    const forward = vi
        .spyOn(window.history, 'forward')
        .mockImplementation(() => {});
    const { page, visit, closes, unload, stop } = open(true);

    await page.find('[data-test="editor-back"]').trigger('click');
    await page.find('form').trigger('keydown.esc');
    expect(closes()).toBe(0);
    expect(visit()).toBe(true);
    expect(unload()).toBe(true);

    // A save keeps the state of the page and passes; signing out does not.
    ask.mockClear();
    expect(visit({ preserveState: true })).toBe(false);
    expect(ask).not.toHaveBeenCalled();
    expect(
        visit({
            preserveState: true,
            url: new URL('https://app.example/logout'),
        }),
    ).toBe(true);

    // "Back" of the browser: the router never hears of it, and the page stays.
    const router = vi.fn();
    window.addEventListener('popstate', router);
    window.dispatchEvent(new PopStateEvent('popstate'));
    window.dispatchEvent(new PopStateEvent('popstate'));
    expect(forward).toHaveBeenCalledTimes(1);
    expect(router).not.toHaveBeenCalled();

    ask.mockReturnValue(true);
    await page.find('[data-test="editor-back"]').trigger('click');
    expect(closes()).toBe(1);

    page.unmount();
    expect(stop).toHaveBeenCalled();
    expect(unload()).toBe(false);
    window.removeEventListener('popstate', router);
});

it('saves with Enter and offers "Finish" only to who may issue', async () => {
    const issuer = open(false).page;
    await issuer.find('form').trigger('submit');
    await issuer.find('[data-test="finish-draft"]').trigger('click');
    expect(issuer.emitted('save')).toHaveLength(1);
    expect(issuer.emitted('finish')).toHaveLength(1);
    // The first submit button is the one Enter presses.
    expect(issuer.find('[type="submit"]').attributes('data-test')).toBe(
        'save-draft',
    );
    issuer.unmount();

    const writer = open(false, false).page;
    expect(writer.find('[data-test="finish-draft"]').exists()).toBe(false);
    writer.unmount();
});
