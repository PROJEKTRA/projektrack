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
    /** String ids of what the numbers leave out or take off, below the chart. */
    notes?: string[];
};

/** The result of the period (Dashboard::resultFor): net amounts in minor units, a value per month. */
export type PeriodResult = {
    currency: string;
    /** Y-m */
    labels: string[];
    income: number[];
    expense: number[];
    totals: { income: number; expense: number; result: number };
    /** Amounts in other currencies were left out. */
    partial: boolean;
    /** Some are in it at the rate on the document. */
    converted: boolean;
    links: { label: string; href: string }[];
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

/**
 * Ends of the value axis in steps of one size. Without a value below zero it is
 * four steps up; with one, as many up and down as the largest stacks need.
 */
export function axisEnds(
    up: number,
    down: number,
    unit: number,
): { top: number; low: number; step: number } {
    const step = niceMax(Math.max(up, down), unit) / 4;

    return down > 0
        ? {
              top: Math.ceil(up / step) * step,
              low: Math.ceil(down / step) * step,
              step,
          }
        : { top: step * 4, low: 0, step };
}

/** Sum of all series at each column. */
export function stackTotals(chart: Chart): number[] {
    return chart.labels.map((_, i) =>
        chart.series.reduce((sum, s) => sum + (s.values[i] ?? 0), 0),
    );
}
