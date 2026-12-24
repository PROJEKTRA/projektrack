// Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
// SPDX-License-Identifier: AGPL-3.0-only

import { flushPromises, shallowMount } from '@vue/test-utils';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { Dialog } from '@/components/ui/dialog';
import PdfPreview from './PdfPreview.vue';

vi.mock('@/i18n/strings', () => ({ t: (key: string) => key }));

const revoke = vi.fn();
beforeEach(() => {
    URL.createObjectURL = vi.fn(() => 'blob:preview');
    URL.revokeObjectURL = revoke;
});
afterEach(() => vi.unstubAllGlobals());

const answer = (type: string, status = 200) =>
    vi.fn(async () => ({
        ok: status === 200,
        headers: new Headers({ 'content-type': type }),
        blob: async () => new Blob(['%PDF-1.7']),
    }));

const mountPreview = (viewer = true) => {
    vi.stubGlobal('navigator', { pdfViewerEnabled: viewer });

    return shallowMount(PdfPreview, {
        props: { url: '/invoices/1/pdf', name: 'R-1' },
        global: {
            mocks: { $t: (key: string) => key },
            renderStubDefaultSlot: true,
        },
    });
};
const toggle = async (
    preview: ReturnType<typeof mountPreview>,
    open: boolean,
) => {
    preview.findComponent(Dialog).vm.$emit('update:open', open);
    await flushPromises();
};

it('loads the document only when it is opened and frees it on close', async () => {
    const fetch = answer('application/pdf');
    vi.stubGlobal('fetch', fetch);
    const preview = mountPreview();
    expect(fetch).not.toHaveBeenCalled();

    await toggle(preview, true);
    expect(preview.find('iframe').attributes('src')).toBe('blob:preview');
    expect(preview.find('iframe').attributes('title')).toBe('R-1');

    await toggle(preview, false);
    expect(revoke).toHaveBeenCalledWith('blob:preview');
    expect(preview.find('iframe').exists()).toBe(false);
});

// An error or sign-in page in the frame would run as a page of this site.
it('puts nothing but a PDF into the frame', async () => {
    for (const fetch of [
        answer('text/html; charset=UTF-8'),
        answer('application/pdf', 403),
    ]) {
        vi.stubGlobal('fetch', fetch);
        const preview = mountPreview();
        await toggle(preview, true);
        expect(preview.find('iframe').exists()).toBe(false);
        expect(preview.text()).toContain('core:preview.failed');
    }
});

it('offers the download where the browser has no viewer', async () => {
    const fetch = answer('application/pdf');
    vi.stubGlobal('fetch', fetch);
    const preview = mountPreview(false);

    await toggle(preview, true);
    expect(fetch).not.toHaveBeenCalled();
    expect(preview.text()).toContain('core:preview.no_viewer');
    expect(preview.find('a[download]').attributes('href')).toBe(
        '/invoices/1/pdf',
    );
});

// The type of the header decides what the frame renders: only exactly a PDF, and framed as one.
it('takes a PDF type with parameters and nothing that only starts like one', async () => {
    for (const [type, shown] of [
        ['application/pdf; charset=binary', true],
        ['Application/PDF', true],
        ['application/pdf-x', false],
        ['application/pdf, text/html', false],
    ] as const) {
        vi.stubGlobal('fetch', answer(type));
        const preview = mountPreview();
        await toggle(preview, true);
        expect(preview.find('iframe').exists(), type).toBe(shown);
    }

    const sliced = vi.mocked(URL.createObjectURL).mock.calls.at(-1)![0] as Blob;
    expect(sliced.type).toBe('application/pdf');
});

it('makes no copy when the page is left while the document loads', async () => {
    let deliver!: (blob: Blob) => void;
    vi.stubGlobal(
        'fetch',
        vi.fn(async () => ({
            ok: true,
            headers: new Headers({ 'content-type': 'application/pdf' }),
            blob: () => new Promise<Blob>((resolve) => (deliver = resolve)),
        })),
    );
    const preview = mountPreview();
    await toggle(preview, true);
    preview.unmount();
    deliver(new Blob(['%PDF-1.7']));
    await flushPromises();

    expect(URL.createObjectURL).not.toHaveBeenCalled();
});

// S-1703: with a body it stands in the page and follows the input.
const inline = (lines: string) =>
    shallowMount(PdfPreview, {
        props: { url: '/invoices/1/draft-preview', name: 'P', body: { lines } },
        global: {
            mocks: { $t: (key: string) => key },
            renderStubDefaultSlot: true,
        },
    });

it('posts the unsaved input, and again only once after a pause in the changes', async () => {
    vi.useFakeTimers();
    vi.stubGlobal('navigator', { pdfViewerEnabled: true });
    const fetch = answer('application/pdf');
    vi.stubGlobal('fetch', fetch);
    const preview = inline('a');
    await flushPromises();

    expect(preview.findComponent(Dialog).exists()).toBe(false);
    expect(preview.find('iframe').attributes('src')).toBe('blob:preview');
    const [url, options] = fetch.mock.calls[0] as unknown as [
        string,
        RequestInit,
    ];
    expect([url, options.method, options.body]).toEqual([
        '/invoices/1/draft-preview',
        'POST',
        '{"lines":"a"}',
    ]);

    await preview.setProps({ body: { lines: 'ab' } });
    await preview.setProps({ body: { lines: 'abc' } });
    expect(fetch).toHaveBeenCalledTimes(1);
    await vi.advanceTimersByTimeAsync(500);
    expect(fetch).toHaveBeenCalledTimes(2);
    expect(
        (fetch.mock.calls[1] as unknown as [string, RequestInit])[1].body,
    ).toBe('{"lines":"abc"}');
    vi.useRealTimers();
});

it('says why the input was refused and keeps the copy before it', async () => {
    vi.useFakeTimers();
    vi.stubGlobal('navigator', { pdfViewerEnabled: true });
    vi.stubGlobal('fetch', answer('application/pdf'));
    const preview = inline('a');
    await flushPromises();

    vi.stubGlobal(
        'fetch',
        vi.fn(async () => ({
            ok: false,
            status: 422,
            headers: new Headers({ 'content-type': 'application/json' }),
            json: async () => ({ errors: { 'lines.0': ['Text is missing'] } }),
        })),
    );
    await preview.setProps({ body: { lines: '' } });
    await vi.advanceTimersByTimeAsync(500);
    await flushPromises();

    expect(preview.text()).toContain('Text is missing');
    expect(preview.find('iframe').exists()).toBe(true);
    vi.useRealTimers();
});

it('offers the unsaved preview as a download where the browser has no viewer', async () => {
    vi.stubGlobal('navigator', { pdfViewerEnabled: false });
    vi.stubGlobal('fetch', answer('application/pdf'));
    const preview = inline('a');
    await flushPromises();

    expect(preview.find('iframe').exists()).toBe(false);
    expect(preview.find('a[download]').attributes('href')).toBe('blob:preview');
});

it('asks for one unsaved preview at a time, and for the latest input after it', async () => {
    vi.useFakeTimers();
    vi.stubGlobal('navigator', { pdfViewerEnabled: true });
    const pending: (() => void)[] = [];
    const fetch = vi.fn(
        () =>
            new Promise((resolve) =>
                pending.push(() =>
                    resolve({
                        ok: true,
                        headers: new Headers({
                            'content-type': 'application/pdf',
                        }),
                        blob: async () => new Blob(['%PDF-1.7']),
                    }),
                ),
            ),
    );
    vi.stubGlobal('fetch', fetch);
    const preview = inline('a');
    await preview.setProps({ body: { lines: 'ab' } });
    await vi.advanceTimersByTimeAsync(500);
    await preview.setProps({ body: { lines: 'abc' } });
    await vi.advanceTimersByTimeAsync(500);
    expect(fetch).toHaveBeenCalledTimes(1);

    pending[0]();
    await flushPromises();
    expect(fetch).toHaveBeenCalledTimes(2);
    expect(
        (fetch.mock.calls[1] as unknown as [string, RequestInit])[1].body,
    ).toBe('{"lines":"abc"}');
    vi.useRealTimers();
});

it('asks again after the server said to wait', async () => {
    vi.useFakeTimers();
    vi.stubGlobal('navigator', { pdfViewerEnabled: true });
    const fetch = vi.fn(async () => ({
        ok: false,
        status: 429,
        headers: new Headers({ 'retry-after': '3' }),
    }));
    vi.stubGlobal('fetch', fetch);
    inline('a');
    await flushPromises();
    await vi.advanceTimersByTimeAsync(2900);
    expect(fetch).toHaveBeenCalledTimes(1);
    await vi.advanceTimersByTimeAsync(200);
    expect(fetch).toHaveBeenCalledTimes(2);
    vi.useRealTimers();
});
