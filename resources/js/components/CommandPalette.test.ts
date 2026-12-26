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

const reload = vi.hoisted(() => vi.fn());
const page = vi.hoisted(() => ({
    component: 'Projects::Index',
    props: { auth: { permissions: [] as string[] } },
}));
const toast = vi.hoisted(() => ({ success: vi.fn(), error: vi.fn() }));

vi.mock('@inertiajs/vue3', () => ({
    router: { visit, reload },
    usePage: () => page,
}));
vi.mock('vue-sonner', () => ({ toast }));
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
    reload.mockReset();
    toast.success.mockReset();
    toast.error.mockReset();
    page.component = 'Projects::Index';
    page.props.auth.permissions = [];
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

describe('time typed into the palette (S-1847)', () => {
    const data = { work_package_id: 'w1', minutes: 30, add: true };
    const time = {
        groups: [
            {
                key: 'time',
                label: 'Book time',
                hits: [
                    {
                        id: 'w1',
                        title: 'Relaunch: 1 Website',
                        code: '0:30, today',
                        url: '/timesheets?date=2026-08-06',
                        action: {
                            url: '/timesheets/cells',
                            data,
                            done: '0:30 booked',
                            undone: '0:30 taken back',
                        },
                    },
                ],
            },
        ],
    };
    const undo = { take_from: 'e1', minutes: 30, description: null };
    const json = (body: unknown, status = 200) => ({
        ok: status < 400,
        status,
        json: async () => body,
    });
    const sent = (call: number) =>
        JSON.parse((fetcher.mock.calls[call][1] as { body: string }).body);
    const status = () =>
        body().querySelector('[data-test="command-palette-status"]')
            ?.textContent;
    const find = async () => {
        fetcher.mockResolvedValueOnce(json(time));
        await open();
        await type('0:30 website');
        await vi.advanceTimersByTimeAsync(250);
    };

    it('books on Enter, stays on the page and offers to take it back', async () => {
        await find();
        fetcher.mockResolvedValueOnce(json({ entry: { id: 'e1' }, undo }));
        await press('Enter');

        expect(fetcher.mock.calls[1][0]).toBe('/timesheets/cells');
        expect(sent(1)).toEqual(data);
        expect(visit).not.toHaveBeenCalled();
        expect(reload).not.toHaveBeenCalled();
        expect(field()).toBeNull();
        const [said, options] = toast.success.mock.calls[0];
        expect(said).toBe('0:30 booked');

        fetcher.mockResolvedValueOnce(json({ entry: null }));
        options.action.onClick();
        await flushPromises();
        expect(sent(2)).toEqual(undo);
        expect(toast.success).toHaveBeenLastCalledWith('0:30 taken back');
    });

    it('asks only for the text where one is needed', async () => {
        await find();
        fetcher.mockResolvedValueOnce(
            json({ errors: { description: ['Say what you did.'] } }, 422),
        );
        await press('Enter');
        const form = body().querySelector<HTMLFormElement>(
            '[data-test="command-palette-ask"]',
        );
        const input = form?.querySelector('input');
        expect(status()).toContain('Say what you did.');
        expect(document.activeElement).toBe(input);

        if (input) {
            input.value = 'call';
            input.dispatchEvent(new Event('input', { bubbles: true }));
        }

        await flushPromises();
        fetcher.mockResolvedValueOnce(json({ entry: { id: 'e1' }, undo }));
        form?.dispatchEvent(new Event('submit', { cancelable: true }));
        await flushPromises();
        expect(sent(2)).toEqual({ ...data, description: 'call' });
        expect(field()).toBeNull();
    });

    it('says why nothing is booked, and stays open', async () => {
        await find();
        fetcher.mockResolvedValueOnce(
            json({ errors: { date: ['August is locked.'] } }, 422),
        );
        await press('Enter');
        expect(status()).toContain('August is locked.');
        expect(field()).not.toBeNull();
        expect(toast.success).not.toHaveBeenCalled();
    });

    it('shows the new time on a page of time, and says how to type it to who may book', async () => {
        await open();
        expect(status()).not.toContain('core:search.time_hint');
        await press('Escape');
        commandPaletteOpen.value = false;
        await flushPromises();
        page.component = 'Timesheets::Week';
        page.props.auth.permissions = ['timesheets.book'];
        wrapper.unmount();
        wrapper = mount(CommandPalette, {
            attachTo: document.body,
            global: { mocks: { $t: (key: string) => key } },
        });
        await open();
        expect(status()).toContain('core:search.time_hint');
        fetcher.mockResolvedValueOnce(json(time));
        await type('0:30 website');
        await vi.advanceTimersByTimeAsync(250);
        fetcher.mockResolvedValueOnce(json({ entry: { id: 'e1' }, undo }));
        await press('Enter');
        expect(reload).toHaveBeenCalledTimes(1);
    });
});
