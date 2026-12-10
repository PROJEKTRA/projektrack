/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

import { describe, expect, it } from 'vitest';
import { hoursMinutes, monthLabel, niceMax, stackTotals } from './chart';

describe('dashboard charts', () => {
    it('rounds the axis top to whole hours in clean steps', () => {
        expect(niceMax(0, 60)).toBe(240);
        expect(niceMax(150, 60)).toBe(240);
        expect(niceMax(2400, 60)).toBe(2400);
        expect(niceMax(2401, 60)).toBe(4800);
        expect(niceMax(12345, 100)).toBe(20000);
    });

    it('shows durations as hours and minutes', () => {
        expect(hoursMinutes(0)).toBe('0:00');
        expect(hoursMinutes(65)).toBe('1:05');
        expect(hoursMinutes(-30)).toBe('-0:30');
    });

    it('names months in the locale and keeps unknown labels', () => {
        expect(monthLabel('2026-11', 'en')).toBe('Nov 2026');
        expect(monthLabel('2026-11-02', 'en')).toBe('2026-11-02');
    });

    it('adds the series per column', () => {
        expect(
            stackTotals({
                key: 'k',
                title: 't',
                unit: 'minutes',
                labels: ['a', 'b'],
                series: [
                    { label: 'x', values: [1, 2] },
                    { label: 'y', values: [3, 4] },
                ],
            }),
        ).toEqual([4, 6]);
    });
});
