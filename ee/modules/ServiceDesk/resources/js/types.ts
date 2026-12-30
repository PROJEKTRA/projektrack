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
    channel: string;
    type: string | null;
    task: {
        id: string;
        key: string;
        status: string;
        assignee: string | null;
    } | null;
};

/** A file of a mail that did not come through, and why. */
export type HeldFile = { name: string; why: string };

/** A mail in the list of those that wait. */
export type MailRow = {
    id: string;
    status: string;
    reason: string | null;
    email: string | null;
    sender: string;
    subject: string;
    mailbox: string | null;
    arrived_at: string;
};

/** A request with everything staff read of it. */
export type RequestDetails = RequestRow & {
    company_id: string;
    answers: { label: string; value: string }[];
    only_requester: boolean;
    mails_stopped: boolean;
    /** Only when the last mail to the customer did not arrive. */
    delivery: { state: 'queued' | 'failed' | 'bounced'; email: string } | null;
    staff_names: string;
    messages: {
        id: string;
        side: 'customer' | 'staff';
        author: string;
        body: string | null;
        by_mail: boolean;
        quoted: string | null;
        held_back: HeldFile[];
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
