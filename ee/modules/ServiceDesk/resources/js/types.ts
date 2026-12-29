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
        project_id: string;
    } | null;
    priority: string;
};

/** Minutes on the task and its parts, and what the person can choose when booking some (S-1905). */
export type RequestTime = {
    minutes: number;
    book: boolean;
    today: string;
    roles: { id: string; name: string }[];
};

/** A queue with how many requests the person sees in it (S-1897). */
export type Queue = {
    key: string;
    name: string;
    filter: Record<string, string>;
    sort: string;
    own: boolean;
    count: number;
};

/** Where a request stands in the queue somebody came from; no position once it has left. */
export type QueuePlace = {
    key: string;
    /** The queue, or the filters of a list. */
    address: Record<string, string>;
    name: string;
    previous: string | null;
    next: string | null;
    position: number | null;
    total: number;
};

/** What requests can be narrowed down by. */
export type Choices = {
    companies: { id: string; name: string }[];
    kinds: { id: string; name: string }[];
    projects: { id: string; name: string }[];
    people: { id: string; name: string }[];
    priorities: string[];
};

/** A request with everything staff read of it. */
export type RequestDetails = RequestRow & {
    company_id: string;
    answers: { label: string; value: string }[];
    only_requester: boolean;
    mails_stopped: boolean;
    staff_names: string;
    channel: string;
    time: RequestTime;
    /** Who of the team entered it for the customer. */
    entered_by: string | null;
    /** Steps of the task the person can take now that ask for nothing more. */
    steps: { to: string; name: string }[];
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
        take: boolean;
        contact: boolean;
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
