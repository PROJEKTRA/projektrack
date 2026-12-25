/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

export type Status = {
    key: string;
    name: string;
    category: string;
    /** Where it stands in the drawing, when somebody placed it. */
    x?: number | null;
    y?: number | null;
};

type Box = Status & { x: number; y: number; everywhere: boolean };

export type Transition = {
    key: string;
    name: string;
    from: string[];
    to: string;
    who: string;
    roles: string[];
    other: boolean;
    require: string[];
    assign: string;
    tell: string[];
};

/** The ways out of a status for a role, by the same rules as the server. */
export function waysOut(
    transitions: Transition[],
    status: string,
    role: string,
): Transition[] {
    return transitions.filter(
        (x) =>
            x.to !== status &&
            (x.from.length === 0 || x.from.includes(status)) &&
            (x.who === 'anyone' || role === 'lead' || x.who === role),
    );
}

/**
 * A key made once and kept when the name changes. From the clock, so that no
 * older version has it for something else.
 */
export function freeKey(prefix: string, taken: string[]): string {
    let n = Date.now();
    const key = () => `${prefix}_${n.toString(36)}`;

    while (taken.includes(key())) {
        n++;
    }

    return key();
}

const WIDTH = 150;
const GAP = 60;
const HEIGHT = 44;

/** The box at a point of the drawing. */
export function boxAt(boxes: Box[], x: number, y: number): Box | undefined {
    return boxes.find(
        (b) => x >= b.x && x <= b.x + WIDTH && y >= b.y && y <= b.y + HEIGHT,
    );
}

/** From the edge of one box to the edge of another, a little to one side, so that there and back do not cover each other. */
function line(a: Box, b: Box): string {
    const dx = b.x - a.x;
    const dy = b.y - a.y;
    const length = Math.hypot(dx, dy) || 1;
    const aside = { x: (-dy / length) * 8, y: (dx / length) * 8 };
    // The part of the way at which the line leaves a box when it goes in a direction.
    const leaves = (toX: number, toY: number) =>
        Math.min(
            toX ? ((Math.sign(toX) * WIDTH) / 2 - aside.x) / toX : Infinity,
            toY ? ((Math.sign(toY) * HEIGHT) / 2 - aside.y) / toY : Infinity,
        );
    const from = Math.min(1, leaves(dx, dy));
    const to = Math.max(from, 1 - leaves(-dx, -dy) - 4 / length);
    const point = (part: number) =>
        `${Math.round(a.x + WIDTH / 2 + aside.x + dx * part)} ${Math.round(a.y + HEIGHT / 2 + aside.y + dy * part)}`;

    return `M${point(from)} L${point(to)}`;
}

const has = (s: Status): s is Status & { x: number } => typeof s.x === 'number';

/** Statuses that were placed by hand; one without a place stands to the right of all. */
function placed(
    statuses: Status[],
    transitions: Transition[],
    everywhere: Set<string>,
) {
    let next = Math.max(
        ...statuses.map((s) => (has(s) ? s.x + WIDTH + GAP : 0)),
    );
    const boxes = statuses.map((s): Box => {
        const box = {
            ...s,
            x: s.x ?? next,
            y: s.y ?? 0,
            everywhere: everywhere.has(s.key),
        };
        next += has(s) ? 0 : WIDTH + GAP;

        return box;
    });
    const at = new Map(boxes.map((b) => [b.key, b]));
    const arcs = transitions.flatMap((x) =>
        x.from.flatMap((from) => {
            const a = at.get(from);
            const b = at.get(x.to);

            return a && b && a !== b
                ? [
                      {
                          key: `${x.key}-${from}`,
                          forward: b.x >= a.x,
                          path: line(a, b),
                      },
                  ]
                : [];
        }),
    );

    return {
        boxes,
        arcs,
        boxWidth: WIDTH,
        boxHeight: HEIGHT,
        top: 0,
        right: Math.max(...boxes.map((b) => b.x + WIDTH)),
        bottom: Math.max(...boxes.map((b) => b.y + HEIGHT)),
    };
}

/**
 * Boxes in a row, ways forward as arcs above them and ways back below. Ways
 * from everywhere would cross out the drawing, so they are only marked.
 */
export function layout(statuses: Status[], transitions: Transition[]) {
    const everywhere = new Set(
        transitions.filter((x) => x.from.length === 0).map((x) => x.to),
    );

    if (statuses.some(has)) {
        return placed(statuses, transitions, everywhere);
    }

    const at = new Map(statuses.map((s, i) => [s.key, i * (WIDTH + GAP)]));
    const index = new Map(statuses.map((s, i) => [s.key, i]));
    const arcs: { key: string; path: string; forward: boolean }[] = [];
    let top = 0;

    for (const x of transitions) {
        for (const from of x.from) {
            const a = index.get(from);
            const b = index.get(x.to);

            if (a === undefined || b === undefined || a === b) {
                continue;
            }

            const span = Math.abs(a - b);
            const height = 24 + span * 18;
            const forward = b > a;
            top = Math.max(top, height);
            const start =
                (at.get(from) ?? 0) + WIDTH / 2 + (forward ? 18 : -18);
            const end = (at.get(x.to) ?? 0) + WIDTH / 2 + (forward ? -18 : 18);
            arcs.push({
                key: `${x.key}-${from}`,
                forward,
                path: forward
                    ? `M${start} 0 C${start} ${-height} ${end} ${-height} ${end} -6`
                    : `M${start} ${HEIGHT} C${start} ${HEIGHT + height} ${end} ${HEIGHT + height} ${end} ${HEIGHT + 6}`,
            });
        }
    }

    return {
        boxes: statuses.map((s): Box => ({
            ...s,
            x: at.get(s.key) ?? 0,
            y: 0,
            everywhere: everywhere.has(s.key),
        })),
        arcs,
        boxWidth: WIDTH,
        boxHeight: HEIGHT,
        top,
        right: Math.max(0, statuses.length * (WIDTH + GAP) - GAP),
        bottom: HEIGHT + top,
    };
}
