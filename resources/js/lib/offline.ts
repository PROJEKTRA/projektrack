/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

import { ref } from 'vue';

/*
 * Time entered without a network (PRD-TIME-04). It waits on this device, for
 * one person, until the server took it. Signing out removes everything.
 */

export type Captured = {
    key: string;
    work_package_id: string;
    /** The job it was worked in, where the person has one in the project. */
    job_role_id?: string;
    /** The name at the time, so it can be shown without a network. */
    name: string;
    date: string;
    minutes: number;
    description: string;
    /** Why the server refused it. */
    error: string | null;
};

const OWNER = 'offline.person';
const WAITING = 'offline.waiting';

export const waiting = ref<Captured[]>([]);

export function offlinePerson(): string | null {
    return localStorage.getItem(OWNER);
}

function write(): void {
    localStorage.setItem(WAITING, JSON.stringify(waiting.value));
}

function stored(): Captured[] {
    try {
        const kept: unknown = JSON.parse(localStorage.getItem(WAITING) ?? '[]');

        return Array.isArray(kept) ? (kept as Captured[]) : [];
    } catch {
        return [];
    }
}

/** How much would be lost by signing out now. */
export const waitingCount = (): number => stored().length;

/** Load what waits for this person. Another person on the device: everything of the first one goes. */
export async function openOffline(person: string): Promise<void> {
    if (offlinePerson() !== null && offlinePerson() !== person) {
        await forgetOffline();
    }

    if (offlinePerson() === null) {
        waiting.value = [];

        return;
    }

    waiting.value = stored();
}

export function capture(entry: Omit<Captured, 'key' | 'error'>): void {
    waiting.value = [
        ...waiting.value,
        { ...entry, key: crypto.randomUUID(), error: null },
    ];
    write();
}

export function drop(key: string): void {
    waiting.value = waiting.value.filter((e) => e.key !== key);
    write();
}

export function refuse(key: string, why: string): void {
    waiting.value = waiting.value.map((e) =>
        e.key === key ? { ...e, error: why } : e,
    );
    write();
}

/** Whether this browser can do it at all: only over HTTPS. */
export function offlinePossible(): boolean {
    return 'serviceWorker' in navigator && window.isSecureContext;
}

export async function switchOn(person: string): Promise<void> {
    await navigator.serviceWorker.register('/timesheets/offline/worker', {
        scope: '/',
        updateViaCache: 'none',
    });
    localStorage.setItem(OWNER, person);
    await keepPage();
}

/** Keep the page as it is now, with the files it was built from. */
export async function keepPage(): Promise<void> {
    const worker = (await navigator.serviceWorker.ready).active;
    const files = performance
        .getEntriesByType('resource')
        .map((e) => e.name)
        .filter((url) =>
            /^\/(build|strings)\/|^\/favicon/.test(new URL(url).pathname),
        );
    worker?.postMessage({
        type: 'keep',
        urls: [...new Set([...files, new URL('/help', location.href).href])],
    });
}

export async function forgetOffline(): Promise<void> {
    localStorage.removeItem(OWNER);
    localStorage.removeItem(WAITING);
    waiting.value = [];

    if ('caches' in window) {
        await caches.delete('offline-time');
    }

    if ('serviceWorker' in navigator) {
        for (const r of await navigator.serviceWorker.getRegistrations()) {
            await r.unregister();
        }
    }
}
