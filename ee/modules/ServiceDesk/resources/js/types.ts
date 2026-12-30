/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

/** A request in a list for staff. */
export type RequestRow = {
    id: string;
    number: string;
    subject: string;
    company: string;
    requester: string;
    public_status: string;
    arrived_at: string;
    type: string | null;
    task: {
        id: string;
        key: string;
        status: string;
        assignee: string | null;
    } | null;
};

/** A request with everything staff read of it. */
export type RequestDetails = RequestRow & {
    company_id: string;
    answers: { label: string; value: string }[];
    only_requester: boolean;
    mails_stopped: boolean;
    staff_names: string;
    messages: {
        id: string;
        side: 'customer' | 'staff';
        author: string;
        body: string | null;
        removed_at: string | null;
        removed_by: string | null;
        at: string;
        files: { id: string; name: string; bytes: number; scanned: boolean }[];
    }[];
    history: {
        id: string;
        kind: string;
        at: string;
        by: string | null;
        data: Record<string, string | number | boolean | null>;
    }[];
    may: {
        reply: boolean;
        place: boolean;
        note: boolean;
        remove: boolean;
        attach: boolean;
    };
};

/** A form as the customer sees it. */
export type FormKind = {
    id: string | null;
    name: string;
    description: string;
    icon: string;
    questions: {
        id: string;
        kind: string;
        label: string;
        options: { id: string; label: string }[];
        required: boolean;
    }[];
};

/** A question of the company to a contact, in the language of the customer (S-2000). */
export type PortalQuestion = {
    id: string;
    /** Goes back with the answer, so that it counts for this text only. */
    seen: string;
    seller: string;
    text: string;
    until: string;
    note: string;
    locale: string;
    dir: string;
};
