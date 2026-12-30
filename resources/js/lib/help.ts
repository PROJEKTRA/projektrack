/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

import { ref } from 'vue';

/** Set by a page to open the help beside it. */
export const helpOpen = ref(false);

/** What the page is about, as its title says (S-2116): this chapter comes first. */
export const helpThing = ref<string | null>(null);

/** The chapter somebody asked for; it comes before all others until the help closes. */
export const helpAt = ref<string | null>(null);

/** The chapters of the guides about a page (PRD-HELP-01). */
export type Topic = {
    /** The thing a chapter of the guide of terms explains. */
    id: string | null;
    title: string;
    pages: string[];
    html: string;
};
export type Guide = { key: string; title: string; topics: Topic[] };

/*
 * The guides stay on the device after they were opened once, for the way
 * without a network (S-1817). They hold nothing of the company.
 */
const KEPT = 'help.guides';

export function keepGuides(guides: Guide[]): void {
    try {
        localStorage.setItem(
            KEPT,
            JSON.stringify({ lang: document.documentElement.lang, guides }),
        );
    } catch {
        // No room on the device: the help works with a network as always.
    }
}

/** What was kept, in the language of the page; none in another one. */
export function keptGuides(): Guide[] {
    try {
        const kept = JSON.parse(localStorage.getItem(KEPT) ?? 'null') as {
            lang: string;
            guides: Guide[];
        } | null;

        return kept?.lang === document.documentElement.lang &&
            Array.isArray(kept.guides)
            ? kept.guides
            : [];
    } catch {
        return [];
    }
}

/** Nobody is signed in any more. */
export function forgetGuides(): void {
    try {
        localStorage.removeItem(KEPT);
    } catch {
        // Nothing could be kept either.
    }
}
