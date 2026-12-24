/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { flushPromises, mount } from '@vue/test-utils';
import type { VueWrapper } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { ref } from 'vue';
import { commandPaletteOpen } from '@/composables/useCommandPalette';
import CommandPalette from './CommandPalette.vue';

const visit = vi.hoisted(() => vi.fn());

vi.mock('@inertiajs/vue3', () => ({ router: { visit } }));
vi.mock('@/i18n/strings', () => ({ t: (key: string) => key }));
vi.mock('@/composables/useMainNav', () => ({
    useMainNav: () =>
        ref([
            { title: 'Projects page', href: '/projects' },
            { title: 'Timesheet page', href: '/timesheets' },
        ]),
    useQuickActions: () => [
        { title: 'Open notifications', href: '/notifications' },
    ],
}));

const answer = {
    groups: [
        {
            key: 'projects',
            label: 'Projects',
            hits: [
                {
                    id: 'p1',
                    title: '<img src=x onerror=alert(1)> Alfa',
                    code: 'P-00001',
                    url: '/projects/p1',
                },
                {
                    id: 'p2',
                    title: 'Alfa Two',
                    code: 'P-00002',
                    url: '/projects/p2',
                },
            ],
        },
    ],
};

let wrapper: VueWrapper;
const fetcher = vi.fn();
const body = () => document.body;
const field = () =>
    body().querySelector<HTMLInputElement>(
        '[data-test="command-palette-field"]',
    );
const options = () =>
    Array.from(
        body().querySelectorAll<HTMLElement>(
            '[data-test="command-palette-option"]',
        ),
    );
const press = async (key: string, init: KeyboardEventInit = {}) => {
    field()?.dispatchEvent(
        new KeyboardEvent('keydown', { key, bubbles: true, ...init }),
    );
    await flushPromises();
};
const type = async (text: string) => {
    const input = field();
    if (input) {
        input.value = text;
        input.dispatchEvent(new Event('input', { bubbles: true }));
    }
    await flushPromises();
};
const open = async () => {
    document.dispatchEvent(
        new KeyboardEvent('keydown', {
            key: 'k',
            ctrlKey: true,
            bubbles: true,
        }),
    );
    await flushPromises();
};

beforeEach(() => {
    vi.useFakeTimers();
    fetcher.mockReset();
    fetcher.mockResolvedValue({ ok: true, json: async () => answer });
    vi.stubGlobal('fetch', fetcher);
    wrapper = mount(CommandPalette, {
        attachTo: document.body,
        global: { mocks: { $t: (key: string) => key } },
    });
    visit.mockReset();
});

afterEach(() => {
    wrapper.unmount();
    document.body.innerHTML = '';
    vi.useRealTimers();
    vi.unstubAllGlobals();
});

describe('the command palette', () => {
    it('opens on Ctrl+K and on Cmd+K, with the focus in the field, and closes on Escape', async () => {
        expect(field()).toBeNull();

        await open();
        expect(field()).not.toBeNull();
        expect(document.activeElement).toBe(field());

        await press('Escape');
        document.dispatchEvent(
            new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }),
        );
        await flushPromises();
        expect(field()).toBeNull();

        document.dispatchEvent(
            new KeyboardEvent('keydown', {
                key: 'K',
                metaKey: true,
                bubbles: true,
            }),
        );
        await flushPromises();
        expect(field()).not.toBeNull();
    });

    it('opens from the button in the header', async () => {
        await wrapper
            .find('[data-test="command-palette-trigger"]')
            .trigger('click');
        await flushPromises();

        expect(field()).not.toBeNull();
    });

    it('opens from elsewhere, and leaves out its button where the menu has the search field', async () => {
        await wrapper.setProps({ trigger: false });
        expect(
            wrapper.find('[data-test="command-palette-trigger"]').exists(),
        ).toBe(false);

        commandPaletteOpen.value = true;
        await flushPromises();

        expect(field()).not.toBeNull();
        expect(document.activeElement).toBe(field());
    });

    it('offers the pages and actions of the menu at first, and narrows them while typing, without asking the server', async () => {
        await open();
        expect(options().map((o) => o.textContent)).toEqual([
            'Projects page',
            'Timesheet page',
            'Open notifications',
        ]);

        await type('n');
        expect(options().map((o) => o.textContent)).toEqual([
            'Open notifications',
        ]);
        await vi.advanceTimersByTimeAsync(500);
        expect(fetcher).not.toHaveBeenCalled();
    });

    it('asks the server 200 ms after the last key, from two characters on, and shows what it finds', async () => {
        await open();
        await type('al');
        await vi.advanceTimersByTimeAsync(150);
        await type('alf');
        await vi.advanceTimersByTimeAsync(150);
        expect(fetcher).not.toHaveBeenCalled();
        expect(
            body().querySelector('[data-test="command-palette-status"]')
                ?.textContent,
        ).toContain('core:search.searching');

        await vi.advanceTimersByTimeAsync(100);
        expect(fetcher).toHaveBeenCalledTimes(1);
        expect(fetcher.mock.calls[0][0]).toBe('/search?q=alf');
        expect(options().map((o) => o.textContent)).toEqual([
            expect.stringContaining('Alfa'),
            expect.stringContaining('Alfa Two'),
        ]);
    });

    it('shows a note when nothing is found and when the search fails', async () => {
        fetcher.mockResolvedValueOnce({
            ok: true,
            json: async () => ({ groups: [] }),
        });
        await open();
        await type('zzz');
        await vi.advanceTimersByTimeAsync(250);
        expect(
            body().querySelector('[data-test="command-palette-status"]')
                ?.textContent,
        ).toContain('core:search.empty');

        fetcher.mockResolvedValueOnce({
            ok: false,
            status: 429,
            json: async () => ({}),
        });
        await type('zzzz');
        await vi.advanceTimersByTimeAsync(250);
        expect(
            body().querySelector('[data-test="command-palette-status"]')
                ?.textContent,
        ).toContain('core:search.error');
    });

    it('moves with the arrow keys, wraps around and opens the chosen entry with Enter', async () => {
        await open();
        const selected = () =>
            options().findIndex(
                (o) => o.getAttribute('aria-selected') === 'true',
            );
        expect(selected()).toBe(0);
        expect(field()?.getAttribute('aria-activedescendant')).toBe(
            options()[0].id,
        );

        await press('ArrowDown');
        await press('ArrowDown');
        expect(selected()).toBe(2);
        await press('ArrowDown');
        expect(selected()).toBe(0);
        await press('ArrowUp');
        expect(selected()).toBe(2);

        await press('Enter');
        expect(visit).toHaveBeenCalledWith('/notifications');
        expect(field()).toBeNull();
    });

    it('opens a found entry by a click', async () => {
        await open();
        await type('alf');
        await vi.advanceTimersByTimeAsync(250);
        options()[1].click();
        await flushPromises();

        expect(visit).toHaveBeenCalledWith('/projects/p2');
    });

    it('prints what was found as text, never as markup', async () => {
        await open();
        await type('alf');
        await vi.advanceTimersByTimeAsync(250);

        expect(body().querySelector('img')).toBeNull();
        expect(options()[0].textContent).toContain(
            '<img src=x onerror=alert(1)> Alfa',
        );
        expect(options()[0].querySelector('mark')?.textContent).toBe('Alf');
        expect(options()[0].querySelector('bdi')?.textContent).toBe('P-00001');
    });

    it('lets an answer that came late be dropped, and starts empty again on the next opening', async () => {
        await open();
        await type('alf');
        await vi.advanceTimersByTimeAsync(250);
        expect(options().length).toBe(2);

        await press('Escape');
        await open();
        expect(field()?.value).toBe('');
        expect(options().map((o) => o.textContent)).toEqual([
            'Projects page',
            'Timesheet page',
            'Open notifications',
        ]);
    });
});
