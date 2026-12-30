/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
export type Named = {
    id: string;
    name: string;
    away?: string | null;
    /** False for a person who may not see the tasks, and so hears of no mention. */
    told?: boolean;
};

/** A project as its pages head it; "manage" opens its settings. */
export type Project = Named & { manage: boolean };

/** A field the company added; without types it is asked for all. */
export type Asked = Named & {
    kind: string;
    required: boolean;
    options: (Named & { active: boolean })[];
    type_ids: string[] | null;
};

export type Row = {
    id: string;
    key: string;
    title: string;
    project_id: string;
    project: string;
    type_id: string;
    type: string;
    level: number;
    parent_id: string | null;
    status: string;
    status_name: string;
    category: string;
    column: string;
    priority: string;
    assignee: Named | null;
    sprint_id: string | null;
    /** Only where the company has products; no field at all without them. */
    release?: Named | null;
    size?: string | null;
    points: string | null;
    estimate_minutes: number | null;
    start_date: string | null;
    due_date: string | null;
    labels: string[];
    /** Points of the checklist, ticked and all; none when there is no list. */
    checks?: { done: number; total: number } | null;
    updated_at: string;
    version: number;
};

export type Options = {
    types: (Named & { level: number; standard?: string | null })[];
    statuses: Named[];
    people: Named[];
    packages: Named[];
    sprints: Named[];
    /** Releases of the product of the project; missing where there are none to see. */
    releases?: Named[];
    /** Where the product of the project counts in sizes. */
    sizes?: string[];
    parents: (Named & { level: number })[];
    labels: string[];
    priorities: string[];
    fields: Asked[];
};

/** A task shown beside the list, with what can be chosen there. */
export type Opened = Details & { people: Named[]; priorities: string[] };

export type Details = Row & {
    checklist: { id: string; text: string; done: boolean }[];
    description: string | null;
    reporter: Named;
    created_at: string;
    resolved_at: string | null;
    work_package: Named | null;
    sprint: Named | null;
    /** The plan of a product that holds the task or its epic. */
    initiative?: (Named & { href: string }) | null;
    /** The idea of a product it was made of. */
    idea?: {
        name: string;
        votes: number;
        customers: number;
        href: string;
    } | null;
    parent: { id: string; key: string; title: string } | null;
    children: Row[];
    transitions: {
        key: string;
        name: string;
        to: string;
        comment: boolean;
        /** It needs an approval: "ask" for it, or "off" where nobody can be asked. */
        approval: 'ask' | 'off' | null;
        missing: string[];
    }[];
    links: { id: string; kind: string; issue: Row }[];
    comments: {
        id: string;
        author: string;
        body: string;
        at: string;
        edited: boolean;
        /** Name of the rule that wrote it, on behalf of the author. */
        rule: string | null;
        own: boolean;
    }[];
    files: {
        id: string;
        name: string;
        bytes: number;
        by: string;
        at: string;
        own: boolean;
    }[];
    history: {
        id: string;
        at: string;
        by: string;
        /** Name of the rule that made the change, on behalf of the person. */
        rule: string | null;
        /** Where the reader can see what that rule did. */
        run: string | null;
        field: string;
        name: string | null;
        old: string | null;
        new: string | null;
    }[];
    time: {
        minutes: number;
        book: boolean;
        today: string;
        /** Who else reads a note on this time. */
        hint: string | null;
        /** The own running timer, here or elsewhere (S-1756). */
        timer: { here: boolean; started_at: string } | null;
        /** The job roles to choose from, the usual one first; empty without a choice. */
        roles: Named[];
        rows: {
            id: string;
            day: string;
            person: string;
            minutes: number;
            note: string | null;
            own: boolean;
        }[];
    };
    fields: (Named & { kind: string; values: string[]; text: string })[];
    watching: boolean;
    watchers: string[];
    may: {
        edit: boolean;
        assign: boolean;
        transition: boolean;
        comment: boolean;
        delete: boolean;
        create: boolean;
    };
};

/** A query somebody keeps. */
export type Kept = Named & {
    pql: string;
    /** Parts of the address of the list (S-1757); null for one kept before. */
    look: Record<string, string> | null;
    shared: boolean;
    own: boolean;
    tile: boolean;
};

export type Column = {
    name: string;
    statuses: string[];
    limit: number | null;
    category: string;
};

export type Sum = { points: number; count: number };

export type Sprint = {
    id: string;
    name: string;
    goal: string | null;
    state: 'planned' | 'active' | 'closed';
    start_date: string | null;
    end_date: string | null;
    plan: Sum | null;
    /** Minutes of the team in it, with and without absences; only in the backlog. */
    hours?: { full: number; free: number } | null;
};

export type Day = { day: string; points: number; count: number };
