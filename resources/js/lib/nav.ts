/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

/** Areas of the main menu (BL-093). An entry without a group stays on top. */
export type NavGroupKey = 'work' | 'time' | 'money' | 'automation' | 'admin';

export type NavGroup<T> = { key: NavGroupKey | null; items: T[] };

/**
 * Entries by area, in the order in which the areas first appear. An area with
 * one visible entry would cost a click for nothing, so that entry moves up.
 */
export function groupNav<T extends { group?: NavGroupKey }>(
    items: T[],
): NavGroup<T>[] {
    const count = new Map<NavGroupKey, number>();
    for (const { group } of items) {
        if (group) {
            count.set(group, (count.get(group) ?? 0) + 1);
        }
    }

    const top: NavGroup<T> = { key: null, items: [] };
    const groups = new Map<NavGroupKey, NavGroup<T>>();
    for (const item of items) {
        const key = item.group;
        if (!key || count.get(key) === 1) {
            top.items.push(item);
            continue;
        }
        const group = groups.get(key) ?? { key, items: [] };
        group.items.push(item);
        groups.set(key, group);
    }

    return [top, ...groups.values()].filter((group) => group.items.length > 0);
}

/** The menu entry of a page: the longest entry path the page lies under. */
export function activePath(paths: string[], current: string): string | null {
    let best: string | null = null;
    for (const path of paths) {
        const under = current === path || current.startsWith(`${path}/`);
        if (under && path.length > (best?.length ?? 0)) {
            best = path;
        }
    }

    return best;
}

/** Open areas: what the person left open, plus the area of the current page. */
export function openGroups(
    remembered: string | null,
    current: NavGroupKey | null,
): string[] {
    let open: string[] = [];
    try {
        const value: unknown = JSON.parse(remembered ?? '[]');
        if (Array.isArray(value)) {
            open = value.filter((key) => typeof key === 'string');
        }
    } catch {
        // A damaged value only means nothing is remembered.
    }

    return current && !open.includes(current) ? [...open, current] : open;
}

export function toggleGroup(open: string[], key: string): string[] {
    return open.includes(key)
        ? open.filter((other) => other !== key)
        : [...open, key];
}
