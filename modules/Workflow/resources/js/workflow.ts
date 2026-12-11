/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

export type Status = { key: string; name: string; category: string };

export type Transition = {
    key: string;
    name: string;
    from: string[];
    to: string;
    who: string;
    require: string[];
    assign: string;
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
            (x.who === 'anyone' ||
                role === 'lead' ||
                (x.who === 'assignee' && role === 'assignee')),
    );
}

/** A key that is not taken yet, made once and kept when the name changes. */
export function freeKey(prefix: string, taken: string[]): string {
    let n = taken.length + 1;

    while (taken.includes(`${prefix}_${n}`)) {
        n++;
    }

    return `${prefix}_${n}`;
}

const WIDTH = 150;
const GAP = 60;
const HEIGHT = 44;

/**
 * Boxes in a row, ways forward as arcs above them and ways back below. Ways
 * from everywhere would cross out the drawing, so they are only marked.
 */
export function layout(statuses: Status[], transitions: Transition[]) {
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

    const everywhere = new Set(
        transitions.filter((x) => x.from.length === 0).map((x) => x.to),
    );

    return {
        boxes: statuses.map((s) => ({
            ...s,
            x: at.get(s.key) ?? 0,
            everywhere: everywhere.has(s.key),
        })),
        arcs,
        boxWidth: WIDTH,
        boxHeight: HEIGHT,
        top,
        width: Math.max(0, statuses.length * (WIDTH + GAP) - GAP),
    };
}
