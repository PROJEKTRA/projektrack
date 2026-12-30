/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

/** What a person said, or null as long as they have not. */
export type Answer = {
    name: string;
    approved: boolean | null;
    comment: string | null;
    at: string | null;
};

export type ApprovalStep = {
    name: string;
    state: 'done' | 'refused' | 'over' | 'now' | 'later';
    everybody: boolean;
    people: Answer[];
};

export type Approval = {
    id: string;
    subject: string;
    /** What AI wrote, and what is sent after a yes. */
    detail: string | null;
    link: string | null;
    status: string;
    asked_by: string;
    due_at: string;
    step: number;
    attempt: number;
    /** Goes back with the answer; null when this person has nothing to answer now. */
    seen: string | null;
    steps: ApprovalStep[];
    votes: Answer[];
};
