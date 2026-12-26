/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { describe, expect, it, vi } from 'vitest';
import { monthChoices } from './months';

vi.mock('@/i18n/strings', () => ({ t: (key: string) => key }));
vi.mock('@/i18n/formats', () => ({ formatMonth: (m: string) => m }));

describe('months to choose', () => {
    it('offers the months of two years back over a new year, and the ones that move', () => {
        const all = monthChoices('2027-01-15', {
            text: 'All',
            isThisMonth: false,
        }).map((c) => c.value);

        expect(all.slice(0, 5)).toEqual([
            '',
            'this',
            'last',
            '2027-01',
            '2026-12',
        ]);
        expect(all.at(-1)).toBe('2025-02');
        expect(all).toHaveLength(27);
    });

    it('does not offer this month twice, and keeps an older one that is shown now', () => {
        const usual = { text: 'This month', isThisMonth: true };
        const all = monthChoices('2026-07-08', usual, '2020-03').map(
            (c) => c.value,
        );

        expect(all.slice(0, 4)).toEqual(['', 'last', '2020-03', '2026-07']);
        expect(monthChoices('2026-07-08', usual, 'last')).toHaveLength(26);
    });
});
