/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

/** The next task link of the page or the one before, past those that are hidden. */
export function walkTasks(step: number): void {
    const list = [
        ...document.querySelectorAll<HTMLElement>('[data-task-link]'),
    ].filter((l) => l.offsetParent !== null);
    const at = list.indexOf(document.activeElement as HTMLElement);
    const next = at < 0 ? (step > 0 ? 0 : list.length - 1) : at + step;
    list[Math.min(Math.max(next, 0), list.length - 1)]?.focus();
}
