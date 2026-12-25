/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import type { Column, Day, Named, Row } from './types';

export type Lanes = 'none' | 'assignee' | 'parent' | 'priority' | 'label';

/**
 * Cards in rows: one for each person, parent, priority or first label that has
 * some, the rest last. `names` are the parents or the priorities.
 */
export function lanes(
    cards: Row[],
    by: Lanes,
    names: Named[],
): { id: string; name: string | null; cards: Row[] }[] {
    if (by === 'none') {
        return [{ id: '', name: null, cards }];
    }

    const of = (c: Row): string | undefined =>
        ({
            parent: c.parent_id ?? undefined,
            assignee: c.assignee?.id,
            priority: c.priority,
            label: c.labels?.[0],
        })[by];
    const found = new Map<string, string>(
        by === 'parent' || by === 'priority'
            ? names.map((n) => [n.id, n.name])
            : cards.flatMap((c) => {
                  const id = of(c);

                  return id
                      ? [[id, by === 'label' ? id : c.assignee!.name] as const]
                      : [];
              }),
    );
    const sorted = [...found];

    // Priorities keep their own order.
    if (by !== 'priority') {
        sorted.sort((a, b) => a[1].localeCompare(b[1]));
    }

    const rows = sorted
        .map(([id, name]) => ({
            id,
            name: name as string | null,
            cards: cards.filter((c) => of(c) === id),
        }))
        .filter((row) => row.cards.length > 0);
    const rest = cards.filter((c) => !found.has(of(c) ?? ''));

    // With no card at all one row stays, so that the columns do not vanish.
    return rest.length > 0 || rows.length === 0
        ? [...rows, { id: '', name: null, cards: rest }]
        : rows;
}

/**
 * A card is moved between columns, not between rows: may it go to this cell?
 * A cell is named by its row and, after the last dash, its column.
 */
export function ownRow(
    rows: ReturnType<typeof lanes>,
    card: string | undefined,
    cell: string | null,
): boolean {
    const row = cell?.slice(0, cell.lastIndexOf('-'));

    return rows.some((r) => r.id === row && r.cards.some((c) => c.id === card));
}

/**
 * What a card needs to belong to the row it is dropped into (BL-098), or null
 * when it already does or the row cannot be set by dropping: labels, and a
 * card cannot have no priority.
 */
export function laneChange(
    card: Row,
    by: Lanes,
    row: string,
): Record<string, string | null> | null {
    const field = {
        assignee: ['assignee_id', card.assignee?.id ?? ''],
        parent: ['parent_id', card.parent_id ?? ''],
        priority: ['priority', card.priority],
    }[by as 'assignee' | 'parent' | 'priority'] as [string, string] | undefined;

    if (!field || field[1] === row || (by === 'priority' && row === '')) {
        return null;
    }

    return { [field[0]]: row === '' ? null : row };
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

export const FIELDS = [
    'type',
    'priority',
    'points',
    'estimate',
    'due',
    'assignee',
    'labels',
    'checklist',
    'age',
] as const;
export type Field = (typeof FIELDS)[number];
export const COLOURS = ['none', 'priority', 'due', 'type', 'label'] as const;
export type Colour = (typeof COLOURS)[number];
export const LANES: Lanes[] = [
    'none',
    'assignee',
    'parent',
    'priority',
    'label',
];

/** How one person likes the board (BL-097). */
export type View = {
    fields: Field[];
    compact: boolean;
    wide: boolean;
    colour: Colour;
    lanes: Lanes;
};

export const DEFAULT_VIEW: View = {
    fields: [
        'type',
        'priority',
        'points',
        'due',
        'assignee',
        'checklist',
        'age',
    ],
    compact: false,
    wide: false,
    colour: 'none',
    lanes: 'none',
};

export function readView(raw: string | null): View {
    let given: Partial<Record<keyof View, unknown>>;

    try {
        given = JSON.parse(raw ?? '{}') ?? {};
    } catch {
        return { ...DEFAULT_VIEW };
    }

    const list = (value: unknown): string[] | null =>
        Array.isArray(value)
            ? value.filter((v): v is string => typeof v === 'string')
            : null;

    return {
        fields:
            list(given.fields)?.filter((f): f is Field =>
                (FIELDS as readonly string[]).includes(f),
            ) ?? DEFAULT_VIEW.fields,
        compact: given.compact === true,
        wide: given.wide === true,
        colour: COLOURS.find((c) => c === given.colour) ?? DEFAULT_VIEW.colour,
        lanes: LANES.find((l) => l === given.lanes) ?? DEFAULT_VIEW.lanes,
    };
}

/** The look and the quick filter as parts of an address (S-1808), and back. */
export function boardAddress(view: View, q: Quick): Record<string, string> {
    return {
        lanes: view.lanes,
        colour: view.colour,
        // No field at all is a choice as well.
        fields: view.fields.join(',') || 'none',
        compact: view.compact ? '1' : '0',
        wide: view.wide ? '1' : '0',
        ...Object.fromEntries(Object.entries(q).filter(([, v]) => v !== '')),
    };
}

export function boardAsked(asked: Record<string, string>): {
    view: string;
    quick: Quick;
} {
    return {
        view: JSON.stringify({
            lanes: asked.lanes,
            colour: asked.colour,
            fields: asked.fields?.split(','),
            compact: asked.compact === '1',
            wide: asked.wide === '1',
        }),
        quick: {
            text: asked.text ?? '',
            assignee: asked.assignee ?? '',
            priority: asked.priority ?? '',
        },
    };
}

/** The quick filter above the board. */
export type Quick = { text: string; assignee: string; priority: string };

export const NO_QUICK: Quick = { text: '', assignee: '', priority: '' };

export function quick(cards: Row[], q: Quick): Row[] {
    const text = q.text.trim().toLocaleLowerCase();

    return cards.filter(
        (c) =>
            (text === '' ||
                `${c.key} ${c.title}`.toLocaleLowerCase().includes(text)) &&
            (q.assignee === '' || (c.assignee?.id ?? 'none') === q.assignee) &&
            (q.priority === '' || c.priority === q.priority),
    );
}

/** Whole days open work has not changed; done work does not stand still. */
export function idleDays(card: Row, today: string, timeZone = 'UTC'): number {
    if (card.category === 'done') {
        return 0;
    }

    // The day it was changed where the company works, as "today" is.
    const changed = new Intl.DateTimeFormat('sv', { timeZone }).format(
        new Date(card.updated_at),
    );

    return Math.max(
        0,
        Math.round((Date.parse(today) - Date.parse(changed)) / 86_400_000),
    );
}

export function late(card: Row, today: string): boolean {
    return (
        card.category !== 'done' &&
        card.due_date !== null &&
        card.due_date < today
    );
}

// Written out, so the styles are made for each.
const TYPE_EDGES = [
    'border-s-4 border-s-chart-1',
    'border-s-4 border-s-chart-2',
    'border-s-4 border-s-chart-3',
    'border-s-4 border-s-chart-4',
    'border-s-4 border-s-chart-5',
];

/** The coloured start edge of a card; the card also says it in words. */
export function edge(
    card: Row,
    colour: Colour,
    today: string,
    types: string[] = [],
): string {
    if (colour === 'type') {
        const at = types.indexOf(card.type_id);

        return at < 0 ? '' : TYPE_EDGES[at % TYPE_EDGES.length]!;
    }

    if (colour === 'label') {
        // One colour for one label: that of the first by the alphabet.
        const first = [...(card.labels ?? [])].sort()[0];

        return first === undefined
            ? ''
            : TYPE_EDGES[
                  [...first].reduce((sum, c) => sum + c.codePointAt(0)!, 0) %
                      TYPE_EDGES.length
              ]!;
    }

    if (colour === 'due') {
        return late(card, today)
            ? 'border-s-4 border-s-destructive'
            : card.due_date
              ? 'border-s-4 border-s-chart-2'
              : '';
    }

    if (colour !== 'priority') {
        return '';
    }

    return (
        {
            highest: 'border-s-4 border-s-destructive',
            high: 'border-s-4 border-s-chart-4',
            low: 'border-s-4 border-s-chart-2',
            lowest: 'border-s-4 border-s-muted-foreground',
        }[card.priority] ?? ''
    );
}
