/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

/** A field of the query language as the server names it. */
export type Word = {
    key: string;
    name: string;
    kind: string;
    values: string[];
};

export type Offer = { text: string; hint?: string; insert: string };

type Token = { text: string; start: number; end: number; quoted: boolean };
type State =
    | 'field'
    | 'sign'
    | 'value'
    | 'list'
    | 'open'
    | 'next'
    | 'join'
    | 'empty'
    | 'by'
    | 'sort'
    | 'way'
    | 'changed';

const KEYWORDS =
    /^(and|or|not|in|is|empty|was|changed|after|before|order|by|asc|desc)$/i;
const SIGNS = /^(=|!=|~|!~|<|<=|>|>=)$/;
const ORDERED = ['number', 'hours', 'date', 'moment', 'priority'];
const DAYS = [
    'today()',
    'startOfWeek()',
    'endOfWeek()',
    'startOfMonth()',
    'endOfMonth()',
    '-7d',
    '+7d',
];

/** A name with quotes where the language needs them. */
export function quote(text: string): string {
    return /^[\p{L}\p{N}_.\-@/:]+$/u.test(text) && !KEYWORDS.test(text)
        ? text
        : `"${text.replace(/["\\]/g, '\\$&')}"`;
}

function tokens(text: string): Token[] {
    const found: Token[] = [];

    for (const m of text.matchAll(
        /"((?:[^"\\]|\\.)*)("|$)|!=|!~|<=|>=|[=~<>(),]|[^\s=!<>~(),"]+/gsu,
    )) {
        found.push({
            text: m[1] === undefined ? m[0] : m[1].replace(/\\(.)/g, '$1'),
            start: m.index,
            end: m.index + m[0].length,
            quoted: m[1] !== undefined,
        });
    }

    return found;
}

/** What comes next after a token. */
function step(state: State, token: Token): State {
    const word = token.quoted ? '' : token.text.toUpperCase();

    if (word === '(' && state === 'field') {
        return 'field';
    }

    if (['join', 'way', 'changed', 'sort'].includes(state)) {
        if (word === 'AND' || word === 'OR') {
            return 'field';
        }

        if (word === 'ORDER') {
            return 'by';
        }
    }

    switch (state) {
        case 'field':
            return word === 'NOT' ? 'field' : word === 'ORDER' ? 'by' : 'sign';
        case 'sign':
            if (SIGNS.test(word)) {
                return 'value';
            }

            return (
                (
                    {
                        IN: 'open',
                        IS: 'empty',
                        WAS: 'value',
                        CHANGED: 'changed',
                    } as Record<string, State>
                )[word] ?? 'sign'
            );
        case 'open':
            return 'list';
        case 'list':
            return 'next';
        case 'next':
            return word === ')' ? 'join' : word === ',' ? 'list' : 'next';
        case 'value':
            return word === 'NOT' ? 'value' : 'join';
        case 'empty':
            return word === 'EMPTY' ? 'join' : 'empty';
        case 'changed':
            return word === 'AFTER' || word === 'BEFORE' ? 'value' : 'changed';
        case 'by':
            return word === 'BY' ? 'sort' : 'by';
        case 'sort':
            return 'way';
        case 'way':
            return word === ',' ? 'sort' : 'way';
        default:
            return state;
    }
}

const plain = (...list: string[]): Offer[] =>
    list.map((text) => ({ text, insert: text }));

/** What fits at the caret, and which part of the text it replaces. */
export function suggest(
    text: string,
    caret: number,
    words: Word[],
): { from: number; to: number; offers: Offer[] } {
    const list = tokens(text.slice(0, caret));
    const last = list.at(-1);
    // The word somebody is still writing is not one yet.
    const partial =
        last && last.end === caret && !/^[=!~<>(),]+$/.test(last.text)
            ? last
            : null;
    let state: State = 'field';
    let field: Word | undefined;

    for (const token of partial ? list.slice(0, -1) : list) {
        if (
            state === 'field' &&
            (token.quoted || !/^(\(|not)$/i.test(token.text))
        ) {
            const name = token.text.toLowerCase();
            field = words.find(
                (w) =>
                    w.key.toLowerCase() === name ||
                    w.name.toLowerCase() === name,
            );
        }

        state = step(state, token);
    }

    const fields = (from: Word[]): Offer[] =>
        from.map((w) => ({
            text: w.name,
            hint: w.key === w.name ? undefined : w.key,
            insert: quote(w.name),
        }));
    const ordered = ORDERED.includes(field?.kind ?? '');
    let offers: Offer[] = [];

    if (state === 'field') {
        offers = [...fields(words), ...plain('NOT', '(')];
    } else if (state === 'sign') {
        offers = plain(
            ...(field?.kind === 'text' ? ['~', '!~'] : ['=', '!=']),
            ...(ordered ? ['<', '<=', '>', '>='] : []),
            ...(field?.kind === 'text' ? ['='] : ['IN (', 'NOT IN (']),
            'IS EMPTY',
            'IS NOT EMPTY',
            ...(field?.key === 'status' ? ['WAS', 'WAS NOT'] : []),
            'CHANGED',
        );
    } else if (state === 'value' || state === 'list') {
        const days = ['date', 'moment'].includes(field?.kind ?? '');
        offers = [
            ...(field?.kind === 'person' ? plain('currentUser()') : []),
            ...(field?.key === 'sprint' ? plain('openSprints()') : []),
            ...(days ? plain(...DAYS) : []),
            ...(field?.values ?? []).map((v) => ({
                text: v,
                insert: quote(v),
            })),
        ];
    } else if (state === 'next') {
        offers = plain(',', ')');
    } else if (state === 'open') {
        offers = plain('(');
    } else if (state === 'empty') {
        offers = plain('EMPTY', 'NOT EMPTY');
    } else if (state === 'by') {
        offers = plain('BY');
    } else if (state === 'sort') {
        offers = fields(words.filter((w) => ordered_by(w)));
    } else if (state === 'way') {
        offers = plain('DESC', 'ASC', ',');
    } else {
        offers = plain(
            ...(state === 'changed' ? ['AFTER', 'BEFORE'] : []),
            'AND',
            'OR',
            'ORDER BY',
            ')',
        );
    }

    const written = partial?.text.toLowerCase() ?? '';
    const starts = (o: Offer) =>
        o.text.toLowerCase().startsWith(written) ||
        (o.hint ?? '').toLowerCase().startsWith(written);
    const fits = offers.filter(
        (o) =>
            written === '' ||
            starts(o) ||
            o.text.toLowerCase().includes(written),
    );

    return {
        from: partial?.start ?? caret,
        to: caret,
        offers: [
            ...fits.filter(starts),
            ...fits.filter((o) => !starts(o)),
        ].slice(0, 12),
    };
}

/** Whether a list can be sorted by a field. */
function ordered_by(word: Word): boolean {
    return (
        [...ORDERED, 'key'].includes(word.kind) ||
        (word.kind === 'text' &&
            !['description', 'comment', 'text'].includes(word.key))
    );
}
