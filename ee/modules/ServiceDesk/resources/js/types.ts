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
        project_id: string;
    } | null;
    priority: string;
    /** The target that is due next. */
    clock: NextClock | null;
    /** Part of the sample (S-1988). */
    sample: boolean;
};

/** Minutes on the task and its parts, and what the person can choose when booking some (S-1905). */
export type RequestTime = {
    minutes: number;
    book: boolean;
    today: string;
    roles: { id: string; name: string }[];
};

/** When a day of service starts and ends; 00:00 as an end is midnight. */
export type Span = { from: string; to: string };

export type ServiceHours = {
    id: string;
    name: string;
    timezone: string;
    region: string;
    company_days: boolean;
    /** Seven days, Monday first. */
    week: Span[][];
    days: { date: string; name: string; spans: Span[] }[];
};

/** Minutes of service to the first reply and to the solution, by priority. */
export type TargetSet = {
    id: string;
    for: 'all' | 'company' | 'contract';
    for_id: string | null;
    name: string | null;
    service_hours_id: string;
    targets: Record<string, { reply: number | null; solve: number | null }>;
    warn_percent: number;
    /** After so long rules hear that nobody has a request (S-1911). */
    nobody_minutes: number | null;
};

/** How far a target is: what is left counts in minutes of service (S-1900). */
export type NextClock = {
    kind: 'reply' | 'solve';
    state: 'running' | 'paused' | 'ended';
    due_at: string | null;
    left_minutes: number | null;
    missed_at: string | null;
};

/** The targets of a request and where they come from (S-1899). */
export type RequestClocks = {
    from: 'all' | 'company' | 'contract';
    contract: string | null;
    /** Somebody wrote to the customer. */
    replied: boolean;
    clocks: (NextClock & {
        target_minutes: number | null;
        used_minutes: number;
        ended_at: string | null;
    })[];
};

/** A queue with how many requests the person sees in it (S-1897). */
export type Queue = {
    key: string;
    name: string;
    filter: Record<string, string>;
    sort: string;
    own: boolean;
    /** Holds only what a rule handed to it (S-1911). */
    handed_only: boolean;
    /** Whom rules tell when something is wrong in it. */
    head_id: string | null;
    /** Among whom rules give its requests out, in this order (S-1910). */
    people: string[];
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
    channels: string[];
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
export type ContractUse = {
    contract: string;
    /** It has ended, is closed, or has not started: no hours. */
    not_running: {
        why: 'ended' | 'closed' | 'not_started';
        on: string | null;
    } | null;
    periods:
        | {
              period: string;
              minutes: number;
              used_minutes: number;
              waiting_minutes: number;
              left_minutes: number;
              part: boolean;
          }[]
        | null;
    ask: string | null;
};

type Named = { id: string; name: string };

type SortPart = 'kind' | 'queue' | 'priority';

/** The last proposal of AI for kind, queue and priority (S-1913). */
export type RequestSorting = {
    state:
        | 'proposed'
        | 'set'
        | 'accepted'
        | 'changed'
        | 'dismissed'
        | 'undone'
        | 'empty';
    /** The rule that asked; null when a person did. */
    rule: string | null;
    /** Who decided. */
    by: string | null;
    proposed: {
        kind: Named | null;
        queue: Named | null;
        priority: string | null;
    };
    /** What was changed in the request, by name. */
    set: Partial<Record<SortPart, string>>;
    unsure: SortPart[];
    reason: string | null;
    undo: boolean;
    /** Only for who may change it. */
    choices: Record<SortPart, { value: string; text: string }[]> | null;
};

export type RequestDetails = RequestRow & {
    company_id: string;
    answers: { label: string; value: string }[];
    only_requester: boolean;
    mails_stopped: boolean;
    /** Only when the last mail to the customer did not arrive. */
    delivery: { state: 'queued' | 'failed' | 'bounced'; email: string } | null;
    /** Nothing new can be sent (S-1998). */
    closed: boolean;
    /** The customer said so; staff have something to do before it closes (S-1996). */
    said_solved_at: string | null;
    /** One for each closing, the latest first (S-1906). */
    ratings: {
        state: string;
        closed_at: string;
        score: number | null;
        comment: string | null;
        answered_at: string | null;
    }[];
    /** The closed request this one is about. */
    follows: { id: string | null; number: string } | null;
    nobody_reads: boolean;
    staff_names: string;
    /** Who stands in for the person who has it; only until when, never why. */
    cover: { until: string; deputy: string } | null;
    channel: string;
    time: RequestTime;
    /** Hours planned for its contract (S-1908); without the right only whom to ask once they are used up. */
    hours: ContractUse | null;
    clocks: RequestClocks | null;
    sorting: RequestSorting | null;
    /** Who of the team entered it for the customer. */
    entered_by: string | null;
    /** Steps of the task the person can take now that ask for nothing more. */
    steps: { to: string; name: string }[];
    messages: {
        id: string;
        side: 'customer' | 'staff';
        author: string;
        body: string | null;
        by_mail: boolean;
        rule: string | null;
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
        /** Ask AI for a draft of the reply (S-2004). */
        draft: boolean;
        /** Ask AI how to sort it (S-1913). */
        sort: boolean;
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

/** The first day of the service desk (S-1988). */
export type Start = {
    steps: { key: string; href: string; done: boolean; skipped: boolean }[];
    sample: 'offered' | 'there' | 'no';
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
