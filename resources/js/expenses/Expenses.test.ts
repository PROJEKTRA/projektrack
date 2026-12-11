/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { describe, expect, it } from 'vitest';
import {
    decimal,
    ratesOn,
    sums,
    typed,
} from '../../../modules/Expenses/resources/js/figures';

const rate = (id: string, from: string, to: string | null) => ({
    id,
    type: 'mileage',
    name: id,
    rate: '0.3000',
    currency: 'EUR',
    valid_from: from,
    valid_to: to,
});

describe('expense figures', () => {
    it('shows minor units as a person types them', () => {
        expect(typed(3600, 'EUR')).toBe('36.00');
        expect(typed(5, 'EUR')).toBe('0.05');
        expect(typed(1200, 'JPY')).toBe('1200');
    });

    it('never hides places of a rate', () => {
        const digits = (text: string) => text.replace(/[^\d]/g, '');
        expect(digits(decimal('0.3000', 2))).toBe('030');
        expect(digits(decimal('0.4250', 2))).toBe('0425');
        expect(digits(decimal('120.00'))).toBe('120');
    });

    it('offers only the rates of the day, both ends included', () => {
        const rates = [
            rate('old', '2026-01-01', '2026-06-30'),
            rate('new', '2026-07-01', null),
        ];
        const ids = (day: string) =>
            ratesOn(rates, 'mileage', day).map((r) => r.id);
        expect(ids('2026-06-30')).toEqual(['old']);
        expect(ids('2026-07-01')).toEqual(['new']);
        expect(ids('2025-12-31')).toEqual([]);
        expect(ratesOn(rates, 'per_diem', '2026-07-01')).toEqual([]);
    });

    it('never adds amounts of different currencies', () => {
        expect(
            sums([
                { amount_minor: 100, currency: 'EUR' },
                { amount_minor: 50, currency: 'BAM' },
                { amount_minor: 1, currency: 'EUR' },
            ]),
        ).toEqual([
            ['BAM', 50],
            ['EUR', 101],
        ]);
    });
});
