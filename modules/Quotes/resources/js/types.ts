/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

/** A job role with its rates of today; the cost only for who may see it. */
export type Role = {
    id: string;
    name: string;
    sales: string | null;
    cost: string | null;
    retired?: boolean;
};

/** A line as typed. */
export type Line = {
    id: string | null;
    kind: string;
    job_role_id: string;
    /** The catalogue item the line was taken from; empty for a typed line. */
    catalog_item_id: string | null;
    description: string;
    quantity: string;
    unit: string;
    unit_price: string;
    unit_cost: string;
    discount: string;
    rate_class: string;
    choice: string;
};

/** A line as stored. Costs are sent only to who may see them. */
export type QuoteLine = {
    id: string;
    position: number;
    kind: string;
    job_role_id: string | null;
    catalog_item_id: string | null;
    description: string;
    quantity: string;
    unit: string;
    unit_price: string;
    unit_cost?: string | null;
    discount: string;
    rate_class: string;
    choice: string;
    chosen: boolean;
    /** Position of the item an alternative takes the place of. */
    replaces: number | null;
    net_minor: number;
    cost_minor?: number | null;
};

export type Version = {
    version: number;
    /** Sent back with a change, so nothing is overwritten unseen. */
    seen: string;
    status: string;
    valid_until: string;
    intro: string | null;
    closing: string | null;
    discount: string;
    subtotal_minor: number;
    discount_minor: number;
    net_minor: number;
    gross_minor: number | null;
    decided_on: string | null;
    decided_name: string | null;
    decision_note: string | null;
    /** The link the customer used: in a mail to whom, or made by whom. */
    online: { recipient: string | null; name: string } | null;
    /** What goes out with this version (S-1835). */
    files: { id: string; name: string; bytes: number; infected: boolean }[];
    problems: string[];
    /** Another VAT status of the company counts from a later day. */
    tax_changes: boolean;
    lines: QuoteLine[];
    cost_minor?: number;
    cost_missing?: boolean;
    margin_minor?: number;
};

/** An item of the catalogue a line can be taken from. */
export type CatalogChoice = {
    id: string;
    name: string;
    description: string;
    unit: string;
    unit_price: string;
    rate_class: string;
};

/** A draft to check: without prices, they come from the rates. */
export type Proposal = {
    request: string;
    intro: string;
    closing: string;
    lines: {
        kind: string;
        job_role_id: string | null;
        description: string;
        quantity: string;
        unit: string;
        choice: string;
    }[];
};
