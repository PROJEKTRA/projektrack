/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { computed, onBeforeUnmount, onMounted, ref, shallowRef } from 'vue';

const KEY = 'work-shortcuts-off';

/** One line of the overview of keys (S-1814). */
export type KeyNote = {
    /** As they stand on the keyboard: pressed together, or one of them. */
    keys: string[];
    /** String that says what happens. */
    text: string;
    /** Whether the key does something here for this person; without it, always. */
    on?: () => boolean;
};

/** A single key of a page and what it does. */
export type PageKey = { text: string; run: () => void; on?: () => boolean };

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

/** The overview of keys is open. */
export const keysOpen = ref(false);

// What the parts of the page on screen have, in the order they came.
const noted = shallowRef<KeyNote[][]>([]);

/** The keys that work on this page for this person. */
export const pageKeys = computed(() =>
    noted.value.flat().filter((k) => k.on?.() ?? true),
);

/** Keys a part of the page handles itself, such as the arrows in a table: only for the overview. */
export function noteKeys(notes: KeyNote[]): void {
    onMounted(() => (noted.value = [...noted.value, notes]));
    onBeforeUnmount(
        () => (noted.value = noted.value.filter((n) => n !== notes)),
    );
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

/** Single keys of a page; the overview lists those that do something here. */
export function useShortcuts(keys: Record<string, PageKey>): void {
    const press = (event: KeyboardEvent) => {
        const key = keys[event.key];

        if (
            key &&
            isFree(event) &&
            !shortcutsOff.value &&
            (key.on?.() ?? true)
        ) {
            event.preventDefault();
            key.run();
        }
    };

    noteKeys(
        Object.entries(keys).map(([key, { text, on }]) => ({
            keys: [key],
            text,
            on: () => !shortcutsOff.value && (on?.() ?? true),
        })),
    );
    onMounted(() => document.addEventListener('keydown', press));
    onBeforeUnmount(() => document.removeEventListener('keydown', press));
}
