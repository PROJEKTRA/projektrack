/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */
import { formatMoney, formatNumber } from '@/i18n/formats';
import { formatHours } from '@/lib/hours';

export type Row = {
    name?: string;
    /** YYYY-MM */
    month?: string;
    currency?: string;
    state: 'known' | 'not_known' | 'few';
    value: number | null;
    missing: number;
    left_out: number;
};

/** A card as the server shows it to who looks. */
export type ShownCard = {
    id: string;
    figure: string;
    name: string;
    formula: string;
    unit: 'minutes' | 'amount' | 'percent' | 'number';
    form: 'number' | 'chart' | 'table';
    size: 'small' | 'medium' | 'large';
    by: string | null;
    of: string | null;
    from: string | null;
    to: string | null;
    rows: Row[];
    more: number;
    too_large: boolean;
};

/** A card as it is put together. */
export type Card = {
    id: string | null;
    figure: string;
    form: string;
    size: string;
    by: string | null;
    of: string | null;
    period: string;
};

export type Choice = {
    figure: string;
    unit: string;
    name: string;
    formula: string;
    forms: string[];
    by: string[];
    of: string[];
    needs_project: boolean;
    period: boolean;
};

export type Targets = Record<
    'project' | 'customer' | 'department',
    { id: string; name: string }[]
>;

export type Boards = {
    first: string | null;
    boards: { name: string; href: string }[];
    shared: string | null;
    arrange: string | null;
};

/** A value in its unit, "5,540.00 BAM"; what is not known has words of its own. */
export function written(value: number, unit: string, currency = 'EUR'): string {
    switch (unit) {
        case 'minutes':
            return formatHours(value);
        case 'amount':
            return formatMoney(value, currency);
        case 'percent':
            return `${formatNumber(value)} %`;
        default:
            return formatNumber(value);
    }
}

/** What a new card starts with, so that it fits its figure. */
export function newCard(choice: Choice, targets: Targets): Card {
    const project = targets.project[0];

    return {
        id: null,
        figure: choice.figure,
        form: 'number',
        size: 'small',
        by: null,
        of: choice.needs_project && project ? `project:${project.id}` : null,
        period: 'this_month',
    };
}

/** Moves a card and says where it is now; nothing moves past an end. */
export function moved<T>(cards: T[], from: number, by: -1 | 1): number {
    const to = from + by;

    if (to < 0 || to >= cards.length) {
        return from;
    }

    cards.splice(to, 0, ...cards.splice(from, 1));

    return to;
}
