/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

/** A step of "Getting started" (S-0936). */
export type Step = {
    label: string;
    href: string;
    done: boolean;
    skipped: boolean;
};

/** Done or skipped: a skipped step counts towards the progress. */
export function isSettled(step: Step): boolean {
    return step.done || step.skipped;
}

export function settledCount(steps: Step[]): number {
    return steps.filter(isSettled).length;
}
