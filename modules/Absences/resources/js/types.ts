/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

/** What an absence meets (PRD-ABS-06). */
export type Conflict = {
    kind: 'person' | 'milestone' | 'sprint';
    name: string;
    project: string | null;
    from: string;
    to: string;
    /** By the hour on one day (S-1854). */
    from_time?: string | null;
    to_time?: string | null;
    /** Asked for, not decided yet. */
    waiting: boolean;
};
