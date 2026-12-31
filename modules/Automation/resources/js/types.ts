/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

import { t } from '@/i18n/strings';

export type Option = {
    value: string;
    text: string;
    /** Of a customer: what amounts beside it are in. */
    currency?: string;
};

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
        | 'steps'
        | 'list';
    required: boolean;
    options?: Option[];
    /** No words can be filled in here. */
    words?: false;
    /** The name of a value for the steps after this one. */
    keeps?: true;
    /** The setting whose choice says the currency of this amount. */
    currency_of?: string;
    /** What an empty choice means. */
    none?: string;
    /** Counts only while the setting named first has one of these values. */
    when?: [string, string[]];
    /** How many entries a list can have, and what each of them holds. */
    max?: number;
    each?: Setting[];
};

/** What a condition can ask for where there is no query. */
export type Field = {
    key: string;
    label: string;
    kind: 'money' | 'number' | 'choices' | 'window';
    /** The choices, or the currencies of an amount. */
    options?: Option[];
};

export type Condition = {
    field: string;
    op: string;
    value: string | string[];
    currency?: string;
    /** Times of the day, for the field that asks when it happened. */
    from?: string;
    to?: string;
    /** Public holidays count as well. */
    holidays?: boolean;
};

export type Trigger = {
    key: string;
    label: string;
    items: string | null;
    settings: Setting[];
    fields: Field[];
    /** The words that only what happened can fill in. */
    values: string[];
    words: Option[];
};

export type Action = {
    key: string;
    label: string;
    items: string | null;
    settings: Setting[];
    /** The rule has it, but this person may not use it. */
    locked?: true;
};

export type Values = Record<string, unknown>;

export type Step = { do: string; settings: Values };

export type Choices = {
    triggers: Trigger[];
    /** What can be asked of every trigger. */
    common: Field[];
    actions: Action[];
};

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
    /** A service account in place of the owner. */
    runs_as: { id: string; name: string } | null;
    enabled: boolean;
    paused: string | null;
    version: number;
    next_run: string | null;
    /** The conditions ask for what the person may not know. */
    hidden: boolean;
    /** What was saved before and cannot be taken any more: the message by its place. */
    wrong: Record<string, string>;
    /** How its steps did, for example how often AI was right. */
    figures: string[];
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
            ['choices', 'steps', 'list'].includes(s.kind) ? [] : '',
        ]),
    );
}

/** The settings that count with what is chosen in the others. */
export const counting = (settings: Setting[], values: Values): Setting[] =>
    settings.filter(
        (s) => !s.when || s.when[1].includes(String(values[s.when[0]] ?? '')),
    );

/** The words of a trigger, and the values its steps keep, also those inside of other steps. */
export function withKept(
    trigger: Trigger,
    steps: Step[],
    actions: Action[],
): Trigger {
    const names = (list: Step[]): string[] =>
        list.flatMap((step) =>
            (actions.find((a) => a.key === step.do)?.settings ?? []).flatMap(
                (s) => {
                    const value = step.settings[s.key];

                    return s.keeps && value
                        ? [String(value)]
                        : s.kind === 'steps' && Array.isArray(value)
                          ? names(value as Step[])
                          : [];
                },
            ),
        );
    const kept = [...new Set(names(steps))];

    return {
        ...trigger,
        words: [
            ...trigger.words,
            ...kept.map((name) => ({
                value: `kept.${name}`,
                text: t('automation:word_kept', { name }),
            })),
        ],
    };
}

/** The options, and what is ticked although it is not offered any more, so that it can be unticked. */
export const withGone = (options: Option[], ticked: string[]): Option[] => [
    ...options,
    ...ticked
        .filter((v) => !options.some((o) => o.value === v))
        .map((value) => ({ value, text: t('automation:gone') })),
];
