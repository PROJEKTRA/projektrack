/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

export type Stage = {
    week: string;
    todo: number;
    in_progress: number;
    done: number;
};

export type Dot = {
    key: string;
    title: string;
    day: string;
    lead_days: number;
    cycle_days: number | null;
};

type Frame = { x: number; y: number; width: number; height: number };

/**
 * A dot for each finished task that has the measure: across by the day it was
 * finished, from `first` to today, up by the days it took.
 */
export function dots(
    points: Dot[],
    measure: 'lead_days' | 'cycle_days',
    first: string,
    top: number,
    frame: Frame,
    today: string = new Date().toLocaleDateString('sv'),
): { key: string; title: string; value: number; x: number; y: number }[] {
    const start = Date.parse(first);
    const span = Math.max(86_400_000, Date.parse(today) - start);

    return points.flatMap((p) => {
        const value = p[measure];

        if (value === null) {
            return [];
        }

        const since = Math.min(span, Math.max(0, Date.parse(p.day) - start));

        return [
            {
                key: p.key,
                title: p.title,
                value,
                x: frame.x + (since / span) * frame.width,
                y: frame.y + frame.height * (1 - value / Math.max(1, top)),
            },
        ];
    });
}
