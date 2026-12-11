/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

export type Option = { value: string; text: string };

/** One input of a trigger or a step. */
export type Setting = {
    key: string;
    label: string;
    kind: 'text' | 'long' | 'number' | 'choice' | 'choices' | 'query' | 'steps';
    required: boolean;
    options?: Option[];
};

export type Trigger = {
    key: string;
    label: string;
    items: string | null;
    settings: Setting[];
    words: Option[];
};

export type Action = {
    key: string;
    label: string;
    items: string | null;
    settings: Setting[];
};

export type Values = Record<string, unknown>;

export type Step = { do: string; settings: Values };

export type Choices = { triggers: Trigger[]; actions: Action[] };

export type Entry = { do: string; what: string; ok: boolean };

export type Run = {
    id: string;
    status: string;
    item: string | null;
    person: string | null;
    version: number;
    at: string;
    resume_at: string | null;
    log: Entry[];
};

export type Rule = {
    id: string;
    name: string;
    project_id: string | null;
    owner: string;
    enabled: boolean;
    paused: string | null;
    version: number;
    next_run: string | null;
    trigger: string;
    on: Values;
    query: string;
    steps: Step[];
};

/** Empty settings, so that every input has something to hold. */
export function blank(settings: Setting[]): Values {
    return Object.fromEntries(
        settings.map((s) => [
            s.key,
            ['choices', 'steps'].includes(s.kind) ? [] : '',
        ]),
    );
}
