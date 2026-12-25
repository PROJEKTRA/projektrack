/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

export type Settings = {
    enabled: boolean;
    redact: boolean;
    month_cost: string;
    user_month_cost: string;
    day_requests: number | null;
    user_day_requests: number | null;
    accepted_at: string | null;
    accepted_by: string | null;
};

export type Provider = {
    id: string;
    name: string;
    kind: string;
    url: string;
    model: string;
    key_print: string | null;
    input_price: string;
    output_price: string;
};

export type Use = {
    key: string;
    label: string;
    risk: string;
    required: string[];
    optional: string[];
    enabled: boolean;
    provider_id: string;
    categories: string[];
    day_requests: number | null;
    month_cost: string;
};

export type Sum = {
    use_case: string;
    model: string;
    person: string;
    requests: number;
    tokens: number;
    cost_minor: number;
    /** Asked by rules in the name of the person. */
    rule: boolean;
};

export type Call = {
    id: string;
    use_case: string;
    provider: string;
    model: string;
    categories: string[];
    status: string;
    accepted: boolean | null;
    rule: boolean;
    at: string;
    person: string;
};
