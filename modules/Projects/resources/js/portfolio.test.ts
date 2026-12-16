/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { describe, expect, it } from 'vitest';
import { nextDirection } from './portfolio';

describe('nextDirection', () => {
    it('flips the sorted column', () => {
        expect(nextDirection('name', 'asc', 'name')).toBe('desc');
        expect(nextDirection('name', 'desc', 'name')).toBe('asc');
    });

    it('starts another column ascending', () => {
        expect(nextDirection('name', 'desc', 'booked')).toBe('asc');
        expect(nextDirection('name', 'asc', 'booked')).toBe('asc');
    });
});
