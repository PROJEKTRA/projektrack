/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { mount } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { forgetGuides } from '@/lib/help';
import HelpPanel from './HelpPanel.vue';

vi.mock('@inertiajs/vue3', () => ({
    usePage: () => ({
        component: 'Dashboard',
        props: {
            auth: { user: { id: 'u' } },
            brand: { links: { help: 'help@example.com' } },
        },
    }),
    router: { on: () => () => undefined },
}));

const guides = (...titles: string[]) => [
    {
        key: 'employee',
        title: 'Guide',
        topics: titles.map((title) => ({
            title,
            pages: [],
            html: `<p>About ${title}</p>`,
        })),
    },
];
const answer = (body: unknown) =>
    Promise.resolve(new Response(JSON.stringify(body)));

/** A page that was loaded anew: nothing is in memory. */
async function opened() {
    const panel = mount(HelpPanel, {
        attachTo: document.body,
        global: { mocks: { $t: (key: string) => key } },
    });
    await panel.get('[data-test="help"]').trigger('click');

    return panel;
}
const text = () => document.body.textContent ?? '';

describe('help without a network (S-1817)', () => {
    beforeEach(() => {
        localStorage.clear();
        document.documentElement.lang = 'bs';
    });
    afterEach(() => {
        vi.unstubAllGlobals();
        document.body.innerHTML = '';
    });

    it('shows every chapter again when the network is gone, and new ones when it is back', async () => {
        vi.stubGlobal('fetch', () =>
            answer({ guides: guides('Time', 'Leave') }),
        );
        let panel = await opened();
        await vi.waitFor(() => expect(text()).toContain('About Leave'));
        panel.unmount();

        const gone = vi.fn(() => Promise.reject(new TypeError('no network')));
        vi.stubGlobal('fetch', gone);
        panel = await opened();
        await vi.waitFor(() => expect(gone).toHaveBeenCalled());
        await vi.waitFor(() => expect(text()).toContain('About Time'));
        expect(text()).toContain('About Leave');
        expect(text()).not.toContain('core:help.failed');
        panel.unmount();

        vi.stubGlobal('fetch', () => answer({ guides: guides('News') }));
        panel = await opened();
        await vi.waitFor(() => expect(text()).toContain('About News'));
        expect(text()).not.toContain('About Time');
        expect(localStorage.getItem('help.guides')).toContain('About News');
        panel.unmount();
    });

    it('has nothing of before in another language or after signing out', async () => {
        vi.stubGlobal('fetch', () => answer({ guides: guides('Time') }));
        let panel = await opened();
        await vi.waitFor(() => expect(text()).toContain('About Time'));
        panel.unmount();
        vi.stubGlobal('fetch', () => Promise.reject(new TypeError('none')));

        document.documentElement.lang = 'de';
        panel = await opened();
        await vi.waitFor(() => expect(text()).toContain('core:help.failed'));
        expect(text()).not.toContain('About Time');
        panel.unmount();

        document.documentElement.lang = 'bs';
        forgetGuides();
        panel = await opened();
        await vi.waitFor(() => expect(text()).toContain('core:help.failed'));
        panel.unmount();
        expect(localStorage.length).toBe(0);
    });

    it('has the own help of the company beside the guide (S-1884)', async () => {
        vi.stubGlobal('fetch', () => answer({ guides: guides('Time') }));
        await opened();
        const link = document.querySelector('[data-test="own-help"]');
        expect(link?.getAttribute('href')).toBe('mailto:help@example.com');
        expect(link?.getAttribute('rel')).toBe('noopener noreferrer');
    });
});
