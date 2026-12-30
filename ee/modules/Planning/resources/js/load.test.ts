/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */
import { describe, expect, it } from 'vitest';
import { bar, shift } from './load';

describe('bar', () => {
    it('ends at the planned hours when they are more than there are', () => {
        // 22:00 firm and 10:00 tentative of 24:00.
        expect(
            bar({
                planned_minutes: 1920,
                tentative_minutes: 600,
                available_minutes: 1440,
            }),
        ).toEqual({ firm: 68.8, tentative: 31.3, available: 75 });
    });

    it('draws nothing where the hours are not known or not shown', () => {
        expect(
            bar({
                planned_minutes: 600,
                tentative_minutes: 0,
                available_minutes: null,
            }),
        ).toBeNull();
        expect(bar({ planned_minutes: 600, tentative_minutes: 0 })).toBeNull();
        expect(
            bar({
                planned_minutes: 0,
                tentative_minutes: 0,
                available_minutes: 0,
            }),
        ).toBeNull();
    });
});

it('goes on by weeks and by months, whatever the day', () => {
    expect(shift('2027-03-22', 'weeks', 1)).toBe('2027-03-29');
    expect(shift('2027-01-31', 'months', 1)).toBe('2027-02-01');
    expect(shift('2027-01-01', 'months', -12)).toBe('2026-01-01');
});
