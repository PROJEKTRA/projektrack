/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

/*
 * Days, columns and lines of a chart over time (PRD-GANTT-01, PRD-GANTT-06).
 * Days are numbers since 1970 in UTC, so no time zone moves them. Everything
 * runs from left to right here; the chart mirrors it when needed.
 */

export type PlanItem = {
    key: string;
    type: string;
    id: string;
    parent: string | null;
    code: string;
    name: string;
    start: string | null;
    end: string | null;
    /** The days of the bar: the own ones, or those of what is below. */
    from: string | null;
    to: string | null;
    summary: boolean;
    done: boolean;
    /** How far a work package is (S-1828). */
    percent?: number;
    people: string[];
    href: string | null;
    editable: boolean;
};
export type LinkKind = 'FS' | 'SS' | 'FF' | 'SF';
export type PlanLink = {
    id: string;
    from: string;
    to: string;
    kind: LinkKind;
    lag: number;
    late: boolean;
};
export type Zoom = 'day' | 'week' | 'month' | 'quarter' | 'year';
export type PlanRow = { item: PlanItem; depth: number; parent: boolean };
/** A column of the head: its first day, its days and how to call it. */
export type Tick = {
    day: number;
    days: number;
    unit: 'day' | 'week' | 'month' | 'quarter' | 'year';
};

/** Pixels per day. */
export const SCALE: Record<Zoom, number> = {
    day: 32,
    week: 14,
    month: 5,
    quarter: 2,
    year: 0.8,
};
const UNITS: Record<Zoom, [Tick['unit'], Tick['unit']]> = {
    day: ['month', 'day'],
    week: ['month', 'week'],
    month: ['year', 'month'],
    quarter: ['year', 'month'],
    year: ['year', 'quarter'],
};

export function dayNumber(day: string): number {
    return Math.round(Date.parse(`${day}T00:00:00Z`) / 86400000);
}

export function dayText(day: number): string {
    return new Date(day * 86400000).toISOString().slice(0, 10);
}

/** Monday is 0. 1 January 1970 was a Thursday. */
export function weekday(day: number): number {
    return (((day + 3) % 7) + 7) % 7;
}

/** The first day of the unit a day is in. */
export function startOf(day: number, unit: Tick['unit']): number {
    if (unit === 'day') {
        return day;
    }

    if (unit === 'week') {
        return day - weekday(day);
    }

    const at = new Date(day * 86400000);
    const month =
        unit === 'year'
            ? 0
            : unit === 'quarter'
              ? Math.floor(at.getUTCMonth() / 3) * 3
              : at.getUTCMonth();

    return Date.UTC(at.getUTCFullYear(), month, 1) / 86400000;
}

function next(day: number, unit: Tick['unit']): number {
    const far = { day: 1, week: 7, month: 32, quarter: 100, year: 370 }[unit];

    return startOf(startOf(day, unit) + far, unit);
}

/** The days a chart shows: every bar and today, whole units, never too few. */
export function frame(
    items: PlanItem[],
    today: string,
    zoom: Zoom,
): { first: number; last: number } {
    const days = items
        .flatMap((i) => [i.from, i.to])
        .filter((d): d is string => d !== null)
        .map(dayNumber);
    days.push(dayNumber(today));
    const least = Math.ceil(900 / SCALE[zoom]);
    const unit = UNITS[zoom][1] === 'day' ? 'week' : UNITS[zoom][1];
    const first = startOf(Math.min(...days) - 7, unit);

    return {
        first,
        last: next(Math.max(Math.max(...days) + 14, first + least), unit) - 1,
    };
}

export function ticks(
    first: number,
    last: number,
    zoom: Zoom,
): { head: Tick[]; columns: Tick[] } {
    const of = (unit: Tick['unit']): Tick[] => {
        const list: Tick[] = [];

        for (let at = first; at <= last; at = next(at, unit)) {
            list.push({
                day: at,
                days: Math.min(next(at, unit), last + 1) - at,
                unit,
            });
        }

        return list;
    };

    return { head: of(UNITS[zoom][0]), columns: of(UNITS[zoom][1]) };
}

/** Items below each other as a tree; what is closed keeps what is below it. */
export function treeRows(items: PlanItem[], closed: Set<string>): PlanRow[] {
    const below = new Map<string | null, PlanItem[]>();
    const known = new Set(items.map((i) => i.key));

    for (const item of items) {
        // Without the one above (a filter may hide it) an item stands at the top.
        const at =
            item.parent !== null && known.has(item.parent) ? item.parent : null;
        below.set(at, [...(below.get(at) ?? []), item]);
    }

    const rows: PlanRow[] = [];
    const walk = (parent: string | null, depth: number): void => {
        for (const item of below.get(parent) ?? []) {
            const more = below.has(item.key);
            rows.push({ item, depth, parent: more });

            if (more && !closed.has(item.key)) {
                walk(item.key, depth + 1);
            }
        }
    };
    walk(null, 0);

    return rows;
}

/** What matches, with everything above it, so that it keeps its place. */
export function narrowed(
    items: PlanItem[],
    matches: (item: PlanItem) => boolean,
): PlanItem[] {
    const byKey = new Map(items.map((i) => [i.key, i]));
    const keep = new Set<string>();

    for (const item of items.filter(matches)) {
        for (
            let at: PlanItem | undefined = item;
            at && !keep.has(at.key);
            at = at.parent === null ? undefined : byKey.get(at.parent)
        ) {
            keep.add(at.key);
        }
    }

    return items.filter((i) => keep.has(i.key));
}

export type Place = { start: number; end: number; y: number };

/** The bends of an arrow between two bars and the way it comes in. */
export function bends(
    from: Place,
    to: Place,
    kind: LinkKind,
    row: number,
): { points: [number, number][]; into: 1 | -1 } {
    const out = kind[0] === 'F' ? 1 : -1;
    const into = kind[1] === 'S' ? 1 : -1;
    const a = out === 1 ? from.end : from.start;
    const b = into === 1 ? to.start : to.end;
    const left = a + 8 * out;
    const right = b - 10 * into;

    // Straight down when there is room between the two.
    if (out === into && (right - left) * out >= 0) {
        return {
            points: [
                [a, from.y],
                [right, from.y],
                [right, to.y],
                [b, to.y],
            ],
            into,
        };
    }

    const between = to.y + (to.y > from.y ? -row / 2 : row / 2);

    return {
        points: [
            [a, from.y],
            [left, from.y],
            [left, between],
            [right, between],
            [right, to.y],
            [b, to.y],
        ],
        into,
    };
}
