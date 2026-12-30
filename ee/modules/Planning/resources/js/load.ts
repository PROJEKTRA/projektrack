/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

export type Cell = {
    planned_minutes: number;
    tentative_minutes: number;
    /** These are left out for people whose figures the company does not show to this person. */
    available_minutes?: number | null;
    other_minutes?: number;
    free_minutes?: number | null;
    over_minutes?: number | null;
    percent?: number | null;
    /** By month: weeks in it that have too much. */
    weeks_over?: number;
    waiting?: boolean;
};

/**
 * The parts of a bar in percent of the larger of available and planned: firm hours, tentative ones, and where the
 * available hours end. Null where nothing can be compared.
 */
export function bar(
    cell: Cell,
): { firm: number; tentative: number; available: number } | null {
    const available = cell.available_minutes;

    if (available === null || available === undefined) {
        return null;
    }

    const whole = Math.max(available, cell.planned_minutes);

    if (whole <= 0) {
        return null;
    }

    const part = (minutes: number) =>
        Math.round((Math.max(0, minutes) * 1000) / whole) / 10;

    return {
        firm: part(cell.planned_minutes - cell.tentative_minutes),
        tentative: part(cell.tentative_minutes),
        available: part(available),
    };
}

/** The day `count` weeks or months further, for the page before and after (Y-m-d). */
export function shift(
    day: string,
    scale: 'weeks' | 'months',
    count: number,
): string {
    const date = new Date(`${day}T00:00:00Z`);

    if (scale === 'weeks') {
        date.setUTCDate(date.getUTCDate() + 7 * count);
    } else {
        date.setUTCDate(1);
        date.setUTCMonth(date.getUTCMonth() + count);
    }

    return date.toISOString().slice(0, 10);
}
