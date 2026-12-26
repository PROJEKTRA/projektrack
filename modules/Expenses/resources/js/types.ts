/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
export type Tabs = { own: boolean; approve: boolean; manage: boolean };

export type Rate = {
    id: string;
    type: string;
    name: string;
    rate: string;
    currency: string;
    valid_from: string;
    valid_to: string | null;
};

export type Expense = {
    id: string;
    project_id: string;
    project: string;
    person?: string;
    /** Of what waits: the person the user decides for as a deputy (S-1844). */
    for?: string | null;
    /** Who approved it, and whose deputy that was; only for who decides on the expense. */
    decided?: { by: string; for: string | null } | null;
    type: string;
    spent_on: string;
    description: string;
    quantity: string | null;
    rate_id: string | null;
    unit_rate: string | null;
    amount_minor: number;
    tax_minor: number;
    currency: string;
    rebillable: boolean;
    receipt: boolean;
    status: string;
    reject_reason: string | null;
    /** The day it was paid back to the person, if it was. */
    paid_back_on: string | null;
    /** Free text of the payer for the payment, such as the reference of the bank transfer. */
    paid_reference: string | null;
    /** Payments that were taken back, the latest first; only for who decides on the expense (S-1832). */
    undone_payments?: {
        paid_back_on: string;
        reference: string | null;
        paid_by: string;
        undone_at: string;
        undone_by: string;
        reason: string;
    }[];
};
