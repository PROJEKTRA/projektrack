/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

// @vitest-environment jsdom
import { router } from '@inertiajs/vue3';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { createApp, nextTick } from 'vue';
import type { App } from 'vue';
import { requestJson } from '@/lib/requestJson';
import CommandPalette from './CommandPalette.vue';

vi.mock('@inertiajs/vue3', () => ({
    router: { visit: vi.fn(), post: vi.fn(), reload: vi.fn() },
}));
vi.mock('@/i18n/strings', () => ({ t: (id: string) => id }));
vi.mock('@/lib/requestJson', () => ({ requestJson: vi.fn() }));
vi.mock('@/composables/useNavigation', async () => {
    const { ref } = await import('vue');

    return {
        useNavigation: () => ref([{ title: 'Invoices', href: '/invoices' }]),
    };
});

const groups = [
    {
        module: 'projects',
        hits: [{ id: 'p1', title: 'Web', hint: 'P-1', href: '/projects/p1' }],
    },
    {
        module: 'timesheets',
        hits: [{ id: 'w1', title: '1 Web site', hint: 'Web', href: null }],
    },
];
let app: App;

beforeEach(() => {
    vi.useFakeTimers();
    vi.stubGlobal(
        'ResizeObserver',
        class {
            observe(): void {}
            unobserve(): void {}
            disconnect(): void {}
        },
    );
    Element.prototype.scrollIntoView = vi.fn();
    vi.mocked(requestJson)
        .mockReset()
        .mockResolvedValue({
            ok: true,
            data: { groups, today: '2026-12-11' },
        });
    vi.mocked(router.visit).mockReset();
    app = createApp(CommandPalette);
    app.config.globalProperties.$t = ((id: string) => id) as never;
    const root = document.createElement('div');
    document.body.append(root);
    app.mount(root);
});

afterEach(() => {
    app.unmount();
    document.body.innerHTML = '';
    vi.useRealTimers();
});

const settle = async (): Promise<void> => {
    await vi.advanceTimersByTimeAsync(300);
    await nextTick();
};
const options = (): HTMLElement[] => [
    ...document.querySelectorAll<HTMLElement>('[role="option"]'),
];

async function search(words: string): Promise<void> {
    window.dispatchEvent(
        new KeyboardEvent('keydown', { key: 'k', ctrlKey: true }),
    );
    await settle();
    const input = document.querySelector<HTMLInputElement>(
        '[data-test="palette"] input',
    )!;
    input.value = words;
    input.dispatchEvent(new Event('input', { bubbles: true }));
    await settle();
}

it('opens with the keyboard, finds and goes to a page', async () => {
    await search('in');
    expect(requestJson).toHaveBeenCalledWith('POST', '/search', {
        words: 'in',
    });
    expect(options().map((o) => o.textContent?.trim())).toEqual([
        'WebP-1',
        '1 Web siteWeb',
        'Invoices',
    ]);
    options()[0]!.click();
    await settle();
    expect(router.visit).toHaveBeenCalledWith('/projects/p1');
});

it('books the time that was typed, once', async () => {
    await search('1:30 web');
    // Only work packages take time.
    expect(options()).toHaveLength(1);
    options()[0]!.click();
    await settle();
    const form = document.querySelector('form')!;
    expect(form.querySelector<HTMLInputElement>('[name="hours"]')!.value).toBe(
        '1:30',
    );
    form.dispatchEvent(new Event('submit', { cancelable: true }));
    form.dispatchEvent(new Event('submit', { cancelable: true }));
    await settle();
    const booked = vi
        .mocked(requestJson)
        .mock.calls.filter(([, url]) => url !== '/search');
    expect(booked).toHaveLength(1);
    expect(booked[0]![2]).toMatchObject({
        work_package_id: 'w1',
        date: '2026-12-11',
        minutes: 90,
        description: null,
    });
    expect(router.reload).toHaveBeenCalled();
});
