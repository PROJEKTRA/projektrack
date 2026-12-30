/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

/** What a person said, or null as long as they have not. */
export type Answer = {
    name: string;
    /** The deputy who answered for the person; of a customer, the name typed with the answer. */
    by: string | null;
    approved: boolean | null;
    comment: string | null;
    at: string | null;
    /** The e-mail with the question to a contact did not leave. */
    unsent: boolean;
};

export type ApprovalStep = {
    name: string;
    /** Asks contacts of the customer. */
    customer: boolean;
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
    /** Who is away, when a deputy answers for them. */
    for: string | null;
    steps: ApprovalStep[];
    votes: Answer[];
};
