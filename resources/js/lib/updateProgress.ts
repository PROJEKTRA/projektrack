/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

/** An update that waits, runs or goes back (S-1879). */
export type Run = {
    phase: string;
    step: string | null;
    from: string;
    to: string;
};

/** What the page knows after it asked: the pages are closed, the update goes on, or it is over. */
export type Heard = { closed: boolean; over: boolean; run: Run | null };

/**
 * Asks how far the update is. While the pages are closed the server answers
 * 503 to everybody, and for a moment it may not answer at all: both mean to
 * ask again. Any other answer without an update means that it is over; the
 * page is then loaded anew, as it may come from another version.
 */
export async function askProgress(url: string, before: Heard): Promise<Heard> {
    try {
        const response = await fetch(url, {
            credentials: 'same-origin',
            headers: { Accept: 'application/json' },
        });

        if (response.status === 503) {
            return { ...before, closed: true };
        }

        if (response.status === 429) {
            return before;
        }

        const run = response.ok
            ? ((await response.json()) as { run: Run | null }).run
            : null;

        return { closed: false, over: run === null, run };
    } catch {
        return before;
    }
}
