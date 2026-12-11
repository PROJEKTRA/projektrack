/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { describe, expect, it } from 'vitest';
import {
    marginPercent,
    plain,
    shown,
} from '../../../modules/Quotes/resources/js/figures';

describe('quote figures', () => {
    it('shows stored decimals as a person types them', () => {
        expect(plain('1.0000')).toBe('1');
        expect(plain('62.5000', 2)).toBe('62.50');
        expect(plain('33.3350', 2)).toBe('33.335');
        expect(plain('100.0000', 2)).toBe('100.00');
        expect(plain(null, 0)).toBe('');
        // An empty cost stays empty, it is not 0.00.
        expect(plain(null, 2)).toBe('');
    });

    it('keeps every decimal of a price in the format of the user', () => {
        expect(shown('33.3350', 2).replace(/[^\d]/g, '')).toBe('33335');
        expect(shown('40.0000')).toBe('40');
    });

    it('gives the margin in percent and nothing for an empty quote', () => {
        expect(marginPercent(160_000, 400_000)).toMatch(/^40[.,]0 %$/);
        expect(marginPercent(-50, 100)).toMatch(/50[.,]0 %$/);
        expect(marginPercent(0, 0)).toBe('');
    });
});
