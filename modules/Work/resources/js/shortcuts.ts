/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { onBeforeUnmount, onMounted, ref } from 'vue';

const KEY = 'work-shortcuts-off';

/** Single keys can get in the way of speech input, so a person can switch them off (WCAG 2.1.4). */
export const shortcutsOff = ref(false);

try {
    shortcutsOff.value = localStorage.getItem(KEY) === '1';
} catch {
    // Storage is blocked: they stay on.
}

export function switchShortcuts(off: boolean): void {
    shortcutsOff.value = off;

    try {
        localStorage.setItem(KEY, off ? '1' : '0');
    } catch {
        // See above.
    }
}

/** Whether a key is meant for the page and not for a field, a button or a dialog. */
export function isFree(event: KeyboardEvent): boolean {
    const at = event.target as HTMLElement | null;

    return (
        !event.ctrlKey &&
        !event.metaKey &&
        !event.altKey &&
        !event.defaultPrevented &&
        !at?.closest(
            'input, textarea, select, [contenteditable="true"], [role="dialog"]',
        )
    );
}

/** Single keys of a page. */
export function useShortcuts(keys: Record<string, () => void>): void {
    const press = (event: KeyboardEvent) => {
        const run = keys[event.key];

        // "?" opens the list, where they can be switched on again.
        if (
            run &&
            isFree(event) &&
            (!shortcutsOff.value || event.key === '?')
        ) {
            event.preventDefault();
            run();
        }
    };

    onMounted(() => document.addEventListener('keydown', press));
    onBeforeUnmount(() => document.removeEventListener('keydown', press));
}

/** The next task link of the page or the one before, past those that are hidden. */
export function walkTasks(step: number): void {
    const list = [
        ...document.querySelectorAll<HTMLElement>('[data-task-link]'),
    ].filter((l) => l.offsetParent !== null);
    const at = list.indexOf(document.activeElement as HTMLElement);
    const next = at < 0 ? (step > 0 ? 0 : list.length - 1) : at + step;
    list[Math.min(Math.max(next, 0), list.length - 1)]?.focus();
}
