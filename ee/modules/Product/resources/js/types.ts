/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */
export type Named = { id: string; name: string };

export type Product = {
    id: string;
    key: string;
    name: string;
    description: string | null;
    state: 'active' | 'closed';
    color: string;
    measure: string;
    /** What a task needs before it is ready. */
    ready_needs: string[];
    /** Something of it is shown on shared roadmaps. */
    outside: boolean;
    responsible: Named | null;
    projects: Named[];
};

/** How much of the work is done, in the measure of the product. */
export type Progress = {
    unit: string;
    all: string;
    done: string;
    percent: number | null;
    count: number;
    done_count: number;
    /** Tasks without an estimate. */
    missing: number;
    /** First and last day among its tasks. */
    first: string | null;
    last: string | null;
    /** Work in projects the reader cannot open is counted too. */
    beyond: boolean;
};

export type Heading = {
    id: string;
    key: string;
    name: string;
    state: string;
    color: string;
    measure: string;
};

export type Release = {
    id: string;
    label: string;
    name: string;
    version: string | null;
    description: string | null;
    state: 'planned' | 'in_progress' | 'released' | 'dropped';
    starts_on: string | null;
    planned_on: string | null;
    released_on: string | null;
    /** Still open after its planned day. */
    late: boolean;
    /** From the planned to the real day; below 0 when it was earlier. */
    days_late: number | null;
    progress: Progress;
};

export type RoadmapRelease = Omit<Release, 'progress'> & {
    product: Named & { color: string };
};

export type Goal = {
    id: string;
    parent_id: string | null;
    title: string;
    reason: string | null;
    state: 'open' | 'reached' | 'not_reached' | 'dropped';
    outcome: string | null;
    starts_on: string | null;
    ends_on: string | null;
    responsible: Named | null;
    initiatives: { id: string; title: string; state: string }[];
    outside: boolean;
    progress: Progress;
};

/** The columns of a roadmap without days. */
export const HORIZONS = ['now', 'next', 'later'] as const;

export type Initiative = {
    id: string;
    product: Named & { color: string };
    horizon: 'now' | 'next' | 'later';
    /** What its days say against the column. */
    hint: 'begins' | 'ended' | null;
    goal: Named | null;
    title: string;
    description: string | null;
    state: 'planned' | 'in_progress' | 'done' | 'dropped';
    starts_on: string | null;
    ends_on: string | null;
    responsible: Named | null;
    projects: Named[];
    progress: Progress;
    /** The last day of its tasks is after the planned end. */
    over: boolean;
    outside: boolean;
};

/** A roadmap for somebody outside: every word comes with it. */
export type SharedPage = {
    title: string;
    seller: string;
    locale: string;
    dir: 'ltr' | 'rtl';
    columns: {
        key: string;
        label: string;
        entries: {
            title: string;
            product?: string;
            goal?: string;
            state?: string;
            when?: string;
        }[];
    }[];
    nothing: string;
};
export const IDEA_STATES = [
    'new',
    'considered',
    'planned',
    'done',
    'declined',
] as const;
export type Idea = {
    id: string;
    title: string;
    description: string | null;
    state: (typeof IDEA_STATES)[number];
    /** Everybody who asked reads it. */
    answer: string | null;
    votes: number;
    /** By the reader. */
    voted: boolean;
    /** How many customers asked for it. */
    customers: number;
    author: string;
    at: string;
    /** Sent from the portal. */
    from_customer: boolean;
    /** Only for who may see customers. */
    company: string | null;
    /** Every customer in the portal sees it by its title for outside. */
    outside: boolean;
    outside_title: string | null;
};

/** An idea as a customer reads it in the portal (S-2071). */
export type PortalIdea = {
    id: string;
    title: string;
    state: (typeof IDEA_STATES)[number];
    answer: string | null;
    product: string;
    /** Of the own customer: only then the rest is there. */
    ours: boolean;
    /** Takes votes. */
    open: boolean;
    voted: boolean;
    /** Null when the product does not show it. */
    votes: number | null;
    by?: string;
    at?: string;
    /** Only for who belongs to several customers. */
    company?: string;
    description?: string | null;
};
/** A task or an epic as it stands in a plan. */
export type Task = {
    id: string;
    key: string;
    title: string;
    project_id: string;
    project: string;
    type: string;
    level: number;
    parent_id: string | null;
    release_id: string | null;
    status_name: string;
    category: string;
    assignee: string | null;
    points: string | null;
    size: string | null;
    minutes: number | null;
    due_date: string | null;
};

export type Change = {
    id: string;
    at: string;
    by: string;
    field: string;
    old: string | null;
    new: string | null;
};

/** Errors by the name of a field, as the form components take them. */
export type Errors = Record<string, string | undefined>;

/** The colors a product can have; they are right in light and dark. */
export const COLORS: Record<string, string> = {
    blue: 'bg-chart-1',
    orange: 'bg-chart-2',
    navy: 'bg-chart-3',
    teal: 'bg-chart-4',
    gray: 'bg-chart-5',
    indigo: 'bg-chart-6',
};
