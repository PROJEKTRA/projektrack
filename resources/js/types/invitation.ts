/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

/** What a module adds to an invitation: things to choose, each with its own options (strings are identifiers). */
export type Offer = {
    label: string;
    option: string;
    add: string;
    items: {
        value: string;
        text: string;
        options: { value: string; text: string }[];
    }[];
};

export type Chosen = { id: string; role: string };
