/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import type { Column, Day, Named, Row } from './types';

export type Lanes = 'none' | 'assignee' | 'parent';

/** Cards in rows: one for each person or parent that has some, the rest last. */
export function lanes(
    cards: Row[],
    by: Lanes,
    parents: Named[],
): { id: string; name: string | null; cards: Row[] }[] {
    if (by === 'none') {
        return [{ id: '', name: null, cards }];
    }

    const names = new Map<string, string>(
        by === 'parent'
            ? parents.map((p) => [p.id, p.name])
            : cards.flatMap((c) =>
                  c.assignee ? [[c.assignee.id, c.assignee.name] as const] : [],
              ),
    );
    const of = (c: Row) => (by === 'parent' ? c.parent_id : c.assignee?.id);
    const rows = [...names]
        .sort((a, b) => a[1].localeCompare(b[1]))
        .map(([id, name]) => ({
            id,
            name: name as string | null,
            cards: cards.filter((c) => of(c) === id),
        }))
        .filter((row) => row.cards.length > 0);
    const rest = cards.filter((c) => !names.has(of(c) ?? ''));

    return rest.length > 0
        ? [...rows, { id: '', name: null, cards: rest }]
        : rows;
}

export function inColumn(cards: Row[], column: Column): Row[] {
    return cards.filter((c) => column.statuses.includes(c.column));
}

/** The status a card gets in a column: one of its own workflow, or none. */
export function statusIn(card: Row, column: Column): string | null {
    const workflow = card.column.slice(0, card.column.indexOf('.') + 1);
    const found = column.statuses.find((s) => s.startsWith(workflow));

    return found ? found.slice(workflow.length) : null;
}

/** Every day of a sprint, with what is left where it is known and an even way down to zero. */
export function burndown(
    days: Day[],
    start: string,
    end: string,
    unit: 'points' | 'count',
    from: number,
): { day: string; left: number | null; ideal: number }[] {
    const known = new Map(days.map((d) => [d.day, d[unit]]));
    const last = [end, ...known.keys()].reduce((a, b) => (a > b ? a : b));
    const list: string[] = [];

    for (
        let at = new Date(`${start}T00:00:00Z`);
        at.toISOString().slice(0, 10) <= last;
        at.setUTCDate(at.getUTCDate() + 1)
    ) {
        list.push(at.toISOString().slice(0, 10));
    }

    const steps = Math.max(1, list.indexOf(end));

    return list.map((day, i) => ({
        day,
        left: known.get(day) ?? null,
        ideal: Math.max(0, from * (1 - i / steps)),
    }));
}
