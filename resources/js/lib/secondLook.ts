/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

/** One question for the yes of a second person, and its answer. */
export type LookAnswer = {
    id: string;
    action: 'send' | 'finalize' | 'cancel' | 'credit';
    status: 'open' | 'approved' | 'refused' | 'replaced';
    asked_by: string | null;
    asked_at: string;
    decided_by: string | null;
    decided_at: string | null;
    reason: string | null;
    amount_minor: number;
    currency: string;
    /** What a cancellation or a credit note would say. */
    details: {
        reason?: string | null;
        lines?: Record<string, string>;
        /** What earlier credit notes gave back. */
        before?: string;
    };
    used: boolean;
    /** Nothing was changed since, and it was not used yet. */
    current: boolean;
    can_decide: boolean;
};

export type Looks = { needed: boolean; answers: LookAnswer[] };

/** Whether the document can go out: nobody has to look at it, or somebody said yes to it as it is. */
export const looked = (looks: Looks | undefined, action: string): boolean =>
    !looks?.needed ||
    looks.answers.some(
        (a) => a.action === action && a.current && a.status === 'approved',
    );
