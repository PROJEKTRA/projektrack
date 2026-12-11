/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { describe, expect, it } from 'vitest';
import type { PlanItem } from './gantt';
import {
    bends,
    dayNumber,
    dayText,
    frame,
    narrowed,
    startOf,
    ticks,
    treeRows,
    weekday,
} from './gantt';

const item = (key: string, parent: string | null = null): PlanItem => ({
    key,
    type: 'package',
    id: key,
    parent,
    code: '',
    name: key,
    start: null,
    end: null,
    from: null,
    to: null,
    summary: false,
    done: false,
    people: [],
    href: null,
    editable: true,
});

describe('days', () => {
    it('counts over leap years and the change of the clock', () => {
        expect(dayNumber('2028-03-01') - dayNumber('2028-02-28')).toBe(2);
        expect(dayNumber('2027-03-29') - dayNumber('2027-03-27')).toBe(2);
        expect(dayText(dayNumber('2026-12-31') + 1)).toBe('2027-01-01');
        expect(weekday(dayNumber('2026-12-07'))).toBe(0);
        expect(dayText(startOf(dayNumber('2026-12-13'), 'week'))).toBe(
            '2026-12-07',
        );
        expect(dayText(startOf(dayNumber('2026-12-13'), 'quarter'))).toBe(
            '2026-10-01',
        );
    });

    it('covers every day with columns of whole units', () => {
        for (const zoom of [
            'day',
            'week',
            'month',
            'quarter',
            'year',
        ] as const) {
            const { first, last } = frame([], '2026-12-11', zoom);
            const { head, columns } = ticks(first, last, zoom);

            for (const list of [head, columns]) {
                expect(list.reduce((n, t) => n + t.days, 0)).toBe(
                    last - first + 1,
                );
            }
        }
    });
});

describe('rows', () => {
    const items = [item('a'), item('c', 'b'), item('b', 'a'), item('d')];

    it('puts items below each other and closes them', () => {
        expect(
            treeRows(items, new Set()).map((r) => [r.item.key, r.depth]),
        ).toEqual([
            ['a', 0],
            ['b', 1],
            ['c', 2],
            ['d', 0],
        ]);
        expect(treeRows(items, new Set(['a'])).map((r) => r.item.key)).toEqual([
            'a',
            'd',
        ]);
        // The one above is hidden.
        expect(treeRows([item('c', 'b')], new Set())[0]?.depth).toBe(0);
    });

    it('keeps what is above a match', () => {
        expect(narrowed(items, (i) => i.key === 'c').map((i) => i.key)).toEqual(
            ['a', 'c', 'b'],
        );
    });
});

it('draws arrows from and to the right ends', () => {
    const a = { start: 0, end: 50, y: 10 };
    const b = { start: 100, end: 150, y: 50 };
    const ends = (kind: 'FS' | 'SS' | 'FF' | 'SF') => {
        const { points } = bends(a, b, kind, 40);

        return [points[0]?.[0], points.at(-1)?.[0]];
    };
    expect(ends('FS')).toEqual([50, 100]);
    expect(ends('SS')).toEqual([0, 100]);
    expect(ends('FF')).toEqual([50, 150]);
    expect(ends('SF')).toEqual([0, 150]);
    expect(bends(a, b, 'FS', 40).points).toHaveLength(4);
    expect(bends(b, a, 'FS', 40).points).toHaveLength(6);
});
