/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

import { t } from '@/i18n/strings';

export type Option = { value: string; text: string };

/** One input of a trigger or a step. */
export type Setting = {
    key: string;
    label: string;
    /** What the company called it, in place of the label. */
    name?: string;
    kind:
        | 'text'
        | 'long'
        | 'number'
        | 'decimal'
        | 'amount'
        | 'choice'
        | 'choices'
        | 'query'
        | 'steps';
    required: boolean;
    options?: Option[];
    /** No words can be filled in here. */
    words?: false;
};

/** What a condition can ask for where there is no query. */
export type Field = {
    key: string;
    label: string;
    kind: 'money' | 'number' | 'choices';
    /** The choices, or the currencies of an amount. */
    options?: Option[];
};

export type Condition = {
    field: string;
    op: string;
    value: string | string[];
    currency?: string;
};

export type Trigger = {
    key: string;
    label: string;
    items: string | null;
    settings: Setting[];
    fields: Field[];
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
    /** The conditions ask for what the person may not know. */
    hidden: boolean;
    /** What was saved before and cannot be taken any more: the message by its place. */
    wrong: Record<string, string>;
    trigger: string;
    on: Values;
    query: string;
    conditions: Condition[];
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

/** The options, and what is ticked although it is not offered any more, so that it can be unticked. */
export const withGone = (options: Option[], ticked: string[]): Option[] => [
    ...options,
    ...ticked
        .filter((v) => !options.some((o) => o.value === v))
        .map((value) => ({ value, text: t('automation:gone') })),
];
