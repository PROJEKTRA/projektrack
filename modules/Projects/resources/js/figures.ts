/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

/**
 * Billable time or value of a contract not yet invoiced (S-0945). Below zero
 * more was invoiced than is approved now, for example after a correction:
 * that is invoiced too much and to be credited, shown as a positive amount
 * under its own label, as the budget switches to "Over budget".
 */
export function invoiceBalance(
    kind: 'time' | 'value',
    amount: number,
): {
    key: 'not_invoiced' | 'not_invoiced_value' | 'credit' | 'credit_value';
    amount: number;
    alert: boolean;
} {
    if (amount < 0) {
        return {
            key: kind === 'time' ? 'credit' : 'credit_value',
            amount: -amount,
            alert: true,
        };
    }

    return {
        key: kind === 'time' ? 'not_invoiced' : 'not_invoiced_value',
        amount,
        alert: false,
    };
}
