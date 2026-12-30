/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

export type Package = {
    id: string;
    code: string;
    name: string;
    open: boolean;
    planned_minutes: number | null;
    allocated_minutes: number;
    start_date: string | null;
    end_date: string | null;
};

export type Member = { id: string; name: string; shown: boolean };

export type Allocation = {
    id: string;
    version: number;
    project_id: string;
    work_package: { id: string; code: string; name: string };
    /** Null when the account was deleted. */
    person: { id: string; name: string; left: boolean; member: boolean } | null;
    start_date: string;
    end_date: string;
    minutes: number;
    minutes_per_week: number | null;
    tentative: boolean;
    /** Of the hours those after the person left. */
    open_minutes: number;
    open_from: string | null;
    /** Only where figures of the person may be seen. */
    weeks_over?: { from: string; to: string; over_minutes: number }[];
};

export type Preview = {
    minutes: number;
    package: {
        planned_minutes: number;
        allocated_minutes: number;
        over_minutes: number;
    } | null;
    /** Only where figures of the person may be seen. */
    person?: {
        days: { date: string; minutes: number; over: boolean | null }[];
        weeks: {
            from: string;
            to: string;
            available_minutes: number | null;
            planned_minutes: number;
            here_minutes: number;
            over_minutes: number | null;
        }[];
    };
};
