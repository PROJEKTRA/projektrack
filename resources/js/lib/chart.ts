/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

/** A chart of the dashboard, as a module sends it (Dashboard::chart). */
export type Chart = {
    key: string;
    title: string;
    unit: 'minutes' | 'money';
    currency?: string;
    href?: string;
    /** Y-m-d (a week from Monday) or Y-m (a month). */
    labels: string[];
    series: { label: string; values: number[] }[];
};

/**
 * Top of the value axis: a clean number at or above the largest stack, so the
 * ticks at quarter steps stay round. Minutes round to whole hours, money to a
 * 1, 2 or 5 step of the major unit (given in minor units per major unit).
 */
export function niceMax(largest: number, unit: number): number {
    if (largest <= 0) {
        return 4 * unit;
    }

    const raw = largest / 4 / unit;
    const power = 10 ** Math.floor(Math.log10(raw));
    const step = [1, 2, 5, 10].find((s) => s * power >= raw) ?? 10;

    return Math.max(1, step * power) * 4 * unit;
}

/** Hours and minutes of a duration: 7:05, never a decimal fraction. */
export function hoursMinutes(minutes: number): string {
    const sign = minutes < 0 ? '-' : '';
    const abs = Math.abs(Math.round(minutes));

    return `${sign}${Math.floor(abs / 60)}:${String(abs % 60).padStart(2, '0')}`;
}

/** Short month of a Y-m label in the locale: "nov 2026", "Nov 2026". */
export function monthLabel(label: string, locale: string): string {
    const match = /^(\d{4})-(\d{2})$/.exec(label);

    if (!match) {
        return label;
    }

    return new Intl.DateTimeFormat(locale, {
        month: 'short',
        year: 'numeric',
        timeZone: 'UTC',
    }).format(new Date(Date.UTC(Number(match[1]), Number(match[2]) - 1, 1)));
}

/** Sum of all series at each column. */
export function stackTotals(chart: Chart): number[] {
    return chart.labels.map((_, i) =>
        chart.series.reduce((sum, s) => sum + (s.values[i] ?? 0), 0),
    );
}
