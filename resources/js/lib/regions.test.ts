/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { describe, expect, it } from 'vitest';
import { REGIONS, regionChoices, regionsOf } from './regions';

describe('regions', () => {
    it.each([
        ['BA', 3],
        ['HR', 21],
        ['RS', 25],
        ['DE', 16],
        ['AT', 9],
        ['CH', 26],
    ])('lists the first-level regions of %s (%i)', (country, count) => {
        const list = REGIONS[country] ?? [];

        expect(list).toHaveLength(count);
        expect(new Set(list).size).toBe(count);
        expect(list.every((r) => r.length > 0 && r.length <= 120)).toBe(true);
    });

    it('has lists for exactly these countries', () => {
        const countries = Object.keys(REGIONS).sort();

        expect(countries).toEqual(['AT', 'BA', 'CH', 'DE', 'HR', 'RS', 'US']);
    });

    it('names the regions as stored', () => {
        expect(regionsOf('BA')).toEqual([
            'Federacija Bosne i Hercegovine',
            'Republika Srpska',
            'Brčko distrikt',
        ]);
        expect(regionsOf('HR')).toContain('Grad Zagreb');
        expect(regionsOf('RS')).toContain('Grad Beograd');
        expect(regionsOf('DE')).toContain('Baden-Württemberg');
    });

    it('leaves other countries to free text', () => {
        expect(regionsOf('ME')).toBeNull();
        expect(regionsOf('')).toBeNull();
        expect(regionsOf(null)).toBeNull();
        expect(regionChoices('FR', 'Bretagne')).toBeNull();
    });

    it('keeps a stored region that is not in the list, at the end', () => {
        expect(regionChoices('AT', 'Wien')).toHaveLength(9);
        expect(regionChoices('AT', 'Bayern')?.at(-1)).toBe('Bayern');
        expect(regionChoices('AT', 'Bayern')).toHaveLength(10);
        expect(regionChoices('AT', null)).toHaveLength(9);
    });
});
