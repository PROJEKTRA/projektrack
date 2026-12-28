/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

import { t } from '@/i18n/strings';

export type Option = { value: string; text: string };
export type Line = {
    description: string | null;
    quantity: string | null;
    unit: string | null;
    price: string | null;
    /** The line of the document it is from (S-1864). */
    source?: string | null;
};
export type Field = {
    name: string;
    kind:
        | 'text'
        | 'long'
        | 'day'
        | 'time'
        | 'amount'
        | 'duration'
        | 'country'
        | 'choice'
        | 'yes'
        | 'lines';
    label: string;
    value: string | boolean | Line[] | null;
    required: boolean;
    options: Option[];
    by: string | null;
    options_by: Record<string, Option[]>;
    /** For each value of the choice it hangs on: the one that is certain, and what to know. */
    chosen_by?: Record<string, string>;
    note_by?: Record<string, string>;
    source: string | null;
    /** What to know about this one value. */
    note?: string | null;
};
export type Proposed = {
    action: string | null;
    title: string | null;
    name: string | null;
    makes: string | null;
    fields: Field[];
    message: string | null;
    note: string | null;
    /** The person saves it on that page, with what is filled in here (S-1865). */
    page: string | null;
};
export type Answer = {
    request: string;
    outcome: 'proposal' | 'cannot' | 'not_allowed' | 'no_match';
    message: string | null;
    link: { url: string; text: string } | null;
    more: boolean;
    steps: Proposed[];
};
export type Done = { id: string; text: string; url: string | null };

/** A proposed step with what the person makes of it. */
export type Step = Proposed & {
    values: Record<string, string | boolean | Line[]>;
    skipped: boolean;
    done: Done | null;
    errors: Record<string, string>;
    /** Why it was not done, where no field is to blame. */
    failed: string;
};

/** One thing said, and what became of it. */
export type Said = {
    id: number;
    command: string;
    busy: boolean;
    message: string;
    answer: Answer | null;
    steps: Step[];
    saving: boolean;
    /** Confirmed or discarded: nothing more to do here. */
    closed: boolean;
    /** Closed with something not taken. */
    discarded: boolean;
    /** A file that can be kept as the receipt of an expense (S-1864). */
    receipt: File | null;
    keep: boolean;
};

/** Where documents may go, and what they can be for; no provider: not allowed (S-1864). */
export type Offer = {
    provider: string | null;
    /** Where photos go (S-1866). */
    pictures: string | null;
    words: boolean;
    purposes: Option[];
};

/** A document being given: read on the server, sent only when the person says so. */
export type Given = {
    id: number;
    file: File;
    reading: boolean;
    failed: string;
    read: {
        kind: 'exact' | 'table' | 'text' | 'picture';
        text: string;
        cut: boolean;
        url: string | null;
    } | null;
    text: string;
    purpose: string;
    /** The call that read the picture. */
    request: string;
};

/** "@2" stands for what the third step makes, until it is made. */
export const madeBy = (value: unknown): number | null => {
    const found = typeof value === 'string' ? /^@(\d+)$/.exec(value) : null;

    return found ? Number(found[1]) : null;
};

/** What is certain for what is chosen in the field it hangs on. */
export const chosenOf = (field: Field, values: Step['values']): string =>
    field.by === null
        ? ''
        : (field.chosen_by?.[String(values[field.by] ?? '')] ?? '');

export function stepOf(proposed: Proposed): Step {
    const values: Step['values'] = {};

    for (const field of proposed.fields) {
        values[field.name] =
            field.value ??
            (chosenOf(field, values) || null) ??
            (field.kind === 'lines' ? [] : field.kind === 'yes' ? false : '');
    }

    return {
        ...proposed,
        values,
        skipped: false,
        done: null,
        errors: {},
        failed: '',
    };
}

/** What can be chosen now: it can hang on another choice, and on steps that are left out. */
export function optionsOf(field: Field, step: Step, steps: Step[]): Option[] {
    const all =
        field.by === null
            ? field.options
            : (field.options_by[String(step.values[field.by] ?? '')] ?? []);

    return all.filter(({ value }) => {
        const maker = madeBy(value);

        return maker === null || steps[maker]?.skipped === false;
    });
}

/** Choices between what is stored and what the document says, not all of them taken. */
export const canTakeAll = (step: Step): boolean =>
    changes(step).length > 1 &&
    changes(step).some((f) => step.values[f.name] !== f.options.at(-1)?.value);

export function takeAll(step: Step): void {
    for (const field of changes(step)) {
        step.values[field.name] = field.options.at(-1)?.value ?? '';
    }
}

/** The value of the document stands last; a list of matches has no stored value to keep. */
const changes = (step: Step): Field[] =>
    ['change_company', 'set_up_seller'].includes(step.action ?? '')
        ? step.fields.filter((f) => f.kind === 'choice' && f.source !== null)
        : [];

const WHY: Record<number, string> = {
    401: 'core:errors.401.message',
    403: 'command_window:not_allowed',
    404: 'core:errors.404.message',
    419: 'core:errors.419.message',
    429: 'core:errors.429.message',
};

/** Why it was not done, and what helps: to try again does not where the session is over. */
export const whyNot = (result: {
    message: string | null;
    status?: number;
}): string =>
    result.message ?? t(WHY[result.status ?? 0] ?? 'command_window:failed');

/** The first step it needs that was not done, else its values with the ids of what was made. */
export function readyValues(
    step: Step,
    steps: Step[],
): { waits: Step } | { values: Record<string, unknown> } {
    const values: Record<string, unknown> = {};

    for (const [name, value] of Object.entries(step.values)) {
        const maker = madeBy(value);

        if (maker !== null && !steps[maker]?.done) {
            return { waits: steps[maker] };
        }

        // An empty field says nothing.
        if (value !== '') {
            values[name] = maker === null ? value : steps[maker].done?.id;
        }
    }

    return { values };
}
