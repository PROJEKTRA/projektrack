/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import type { Place, PlanLink, PlanRow, Tick } from './gantt';
import { bends, dayNumber } from './gantt';

const ROW = 28;
const HEAD = 40;
const NAMES = 280;

/** The chart as a PNG (PRD-GANTT-08), drawn in the browser; nothing leaves it. */
export async function picture(plan: {
    title: string;
    rows: PlanRow[];
    links: PlanLink[];
    first: number;
    last: number;
    scale: number;
    head: Tick[];
    columns: Tick[];
    label: (tick: Tick) => string;
    today: string;
    rtl: boolean;
}): Promise<Blob | null> {
    const { rows, first, scale, rtl } = plan;
    const width = NAMES + (plan.last - first + 1) * scale;
    const height = HEAD + rows.length * ROW + 30;
    const canvas = document.createElement('canvas');
    // Sharp on good screens, but within what every browser can draw.
    const ratio = Math.min(2, 16000 / width, 16000 / height);
    canvas.width = Math.round(width * ratio);
    canvas.height = Math.round(height * ratio);
    const c = canvas.getContext('2d');

    if (!c) {
        return null;
    }

    const m = (x: number) => (rtl ? width - x : x);
    const at = (day: number) => NAMES + (day - first) * scale;
    const box = (x: number, y: number, w: number, h: number, fill: string) => {
        c.fillStyle = fill;
        c.fillRect(rtl ? width - x - w : x, y, w, h);
    };
    const text = (value: string, x: number, y: number, most: number) => {
        let shown = value;

        while (shown.length > 1 && c.measureText(shown).width > most) {
            shown = `${shown.slice(0, -2)}…`;
        }

        c.fillStyle = '#000d0e';
        c.fillText(shown, m(x), y);
    };

    c.scale(ratio, ratio);
    c.direction = rtl ? 'rtl' : 'ltr';
    c.textAlign = 'start';
    c.textBaseline = 'middle';
    box(0, 0, width, height, '#ffffff');
    c.font = '600 13px sans-serif';
    text(plan.title, 8, 20, NAMES - 16);
    c.font = '12px sans-serif';

    for (const [list, y] of [
        [plan.head, 10],
        [plan.columns, 30],
    ] as const) {
        for (const tick of list) {
            box(at(tick.day), y - 10, 1, y === 10 ? 20 : height, '#dddddd');

            if (tick.days * scale > 20) {
                text(
                    plan.label(tick),
                    at(tick.day) + 3,
                    y,
                    tick.days * scale - 4,
                );
            }
        }
    }

    const places = new Map<string, Place>();
    rows.forEach(({ item, depth }, i) => {
        const y = HEAD + i * ROW;
        box(0, y, width, 1, '#eeeeee');
        text(
            `${item.code} ${item.name}`.trim(),
            8 + depth * 14,
            y + ROW / 2,
            NAMES - 16 - depth * 14,
        );

        if (item.from === null || item.to === null) {
            return;
        }

        const start = at(dayNumber(item.from));
        const end = at(dayNumber(item.to) + 1);
        const middle = y + ROW / 2;

        if (item.type === 'milestone') {
            const x = end - scale / 2;
            c.fillStyle = item.done ? '#18794e' : '#c2410c';
            c.beginPath();
            c.moveTo(m(x), middle - 8);
            c.lineTo(m(x + 8), middle);
            c.lineTo(m(x), middle + 8);
            c.lineTo(m(x - 8), middle);
            c.fill();
            places.set(item.key, { start: x, end: x, y: middle });

            return;
        }

        if (item.summary) {
            box(start, middle - 3, end - start, 6, '#4a5a63');
        } else {
            box(
                start,
                middle - 8,
                Math.max(2, end - start),
                16,
                item.done
                    ? '#18794e'
                    : item.type === 'package'
                      ? '#0e285c'
                      : '#257de0',
            );
        }

        places.set(item.key, { start, end, y: middle });
    });
    box(
        at(dayNumber(plan.today)) + scale / 2,
        HEAD,
        1.5,
        rows.length * ROW,
        '#d92d20',
    );

    for (const link of plan.links) {
        const from = places.get(link.from);
        const to = places.get(link.to);

        if (!from || !to) {
            continue;
        }

        const { points, into } = bends(from, to, link.kind, ROW);
        c.strokeStyle = c.fillStyle = link.late ? '#d92d20' : '#4a5a63';
        c.beginPath();
        points.forEach(([x, y], i) =>
            i === 0 ? c.moveTo(m(x), y) : c.lineTo(m(x), y),
        );
        c.stroke();
        const [x, y] = points.at(-1) ?? [0, 0];
        c.beginPath();
        c.moveTo(m(x), y);
        c.lineTo(m(x - 7 * into), y - 4);
        c.lineTo(m(x - 7 * into), y + 4);
        c.fill();
    }

    return new Promise((done) => canvas.toBlob(done, 'image/png'));
}
