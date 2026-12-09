/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { describe, expect, it } from 'vitest';
import { invoiceBalance } from './figures';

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
