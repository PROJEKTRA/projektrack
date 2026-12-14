/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { describe, expect, it } from 'vitest';
import { dots } from './flow';

const frame = { x: 10, y: 0, width: 100, height: 50 };
const points = [
    {
        key: 'A-1',
        title: 'a',
        day: '2026-03-06',
        lead_days: 4,
        cycle_days: null,
    },
    { key: 'A-2', title: 'b', day: '2026-03-11', lead_days: 8, cycle_days: 2 },
];

describe('dots', () => {
    it('places finished tasks by their day and the days they took', () => {
        expect(
            dots(points, 'lead_days', '2026-03-01', 8, frame, '2026-03-11'),
        ).toEqual([
            { key: 'A-1', title: 'a', value: 4, x: 60, y: 25 },
            { key: 'A-2', title: 'b', value: 8, x: 110, y: 0 },
        ]);
    });

    it('leaves out a task without the measure', () => {
        expect(
            dots(points, 'cycle_days', '2026-03-01', 8, frame, '2026-03-11'),
        ).toHaveLength(1);
    });
});
