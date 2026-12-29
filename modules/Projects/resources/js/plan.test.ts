/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { afterEach, describe, expect, it } from 'vitest';
import { formatsMeta, setFormats } from '@/i18n/formats';
import { readPlan } from './plan';

/* FIN-07: the work package dialog never sends text the browser could not read. */

const usual = formatsMeta();
afterEach(() => setFormats(usual));

describe('readPlan', () => {
    it('reads hours as the budget does, in the formats of the person (S-1944)', () => {
        setFormats({ ...usual, locale: 'bs' });
        expect(readPlan('1.500', '', 'BAM', false).values.planned_minutes).toBe(
            90_000,
        );
        setFormats({ ...usual, locale: 'ar' });
        expect(readPlan('١٢٫٥', '', 'BAM', false).values.planned_minutes).toBe(
            750,
        );
    });

    it('reads planned hours and planned cost', () => {
        expect(readPlan('1,5', '1234.50', 'EUR', true)).toEqual({
            values: { planned_minutes: 90, planned_cost_minor: 123450 },
            errors: {},
        });
        expect(readPlan('', ' ', 'EUR', true)).toEqual({
            values: { planned_minutes: null, planned_cost_minor: null },
            errors: {},
        });
    });

    it('leaves the planned cost out for those who may not see cost', () => {
        expect(readPlan('2', '12345678901', 'EUR', false)).toEqual({
            values: { planned_minutes: 120 },
            errors: {},
        });
    });

    it('refuses what it cannot read instead of sending the raw text', () => {
        // Eleven digits would be stored as minor units, six as minutes.
        const plan = readPlan('123456', '12345678901', 'EUR', true);

        expect(plan.values).toEqual({});
        expect(Object.keys(plan.errors).sort()).toEqual([
            'planned_cost_minor',
            'planned_minutes',
        ]);
        expect(readPlan('2', '1.005', 'EUR', true).errors).toHaveProperty(
            'planned_cost_minor',
        );
    });
});
