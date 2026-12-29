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
    responsible: Named | null;
    projects: Named[];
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
