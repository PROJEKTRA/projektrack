/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { describe, expect, it, vi } from 'vitest';
import { againstPlan, costAgainstPlan, invoiceBalance } from './figures';

vi.mock('@/i18n/strings', () => ({
    t: (id: string, args?: object) =>
        args ? `${id} ${Object.values(args).join(' ')}` : id,
}));
vi.mock('@/i18n/formats', () => ({
    formatMoney: (minor: number, currency: string) => `${minor} ${currency}`,
    formatNumber: (value: number) => String(value),
}));

/* FIN-09: more invoiced than approved is not "not yet invoiced". */

describe('invoiceBalance', () => {
    it('shows what is left to invoice', () => {
        expect(invoiceBalance('time', 45)).toEqual({
            key: 'not_invoiced',
            amount: 45,
            alert: false,
        });
        expect(invoiceBalance('value', 0)).toEqual({
            key: 'not_invoiced_value',
            amount: 0,
            alert: false,
        });
    });

    it('shows a negative balance as invoiced too much, to be credited', () => {
        expect(invoiceBalance('time', -15)).toEqual({
            key: 'credit',
            amount: 15,
            alert: true,
        });
        expect(invoiceBalance('value', -2500)).toEqual({
            key: 'credit_value',
            amount: 2500,
            alert: true,
        });
    });
});

/* S-1917: the sign says the direction, and nothing is said before there is a deviation. */

describe('againstPlan', () => {
    it('shows more and less than planned with a sign', () => {
        expect(
            againstPlan({
                deviation_minutes: 240,
                deviation_percent: 10,
                left_minutes: null,
            }),
        ).toMatchObject([{ key: 'deviation', alert: true }]);
        expect(
            againstPlan({
                deviation_minutes: -360,
                deviation_percent: -12,
                left_minutes: null,
            })[0].value,
        ).toContain('-projects:hours 6:00');
    });

    it('shows what is left while the work is open and below its plan', () => {
        expect(
            againstPlan({
                deviation_minutes: null,
                deviation_percent: null,
                left_minutes: 2400,
            }),
        ).toMatchObject([{ key: 'plan_left' }]);
        expect(againstPlan({})).toEqual([]);
        expect(costAgainstPlan({ deviation_cost_minor: null }, 'BAM')).toEqual(
            [],
        );
    });
});
