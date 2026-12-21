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
