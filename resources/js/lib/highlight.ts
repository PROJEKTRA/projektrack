/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

export type TextPart = { text: string; match: boolean };

/**
 * A text cut into the parts that match a search word and those that do not,
 * whatever the case. The parts are plain text for the template to print: no
 * markup is ever built from them, so nothing a user wrote can run.
 */
export function highlight(text: string, word: string): TextPart[] {
    const needle = word.trim().toLocaleLowerCase();
    const hay = text.toLocaleLowerCase();

    // Some letters change their length in lower case: then the positions would not fit.
    if (needle === '' || hay.length !== text.length) {
        return [{ text, match: false }];
    }

    const parts: TextPart[] = [];
    let from = 0;
    for (
        let at = hay.indexOf(needle);
        at !== -1;
        at = hay.indexOf(needle, from)
    ) {
        if (at > from) {
            parts.push({ text: text.slice(from, at), match: false });
        }
        parts.push({ text: text.slice(at, at + needle.length), match: true });
        from = at + needle.length;
    }

    return from < text.length
        ? [...parts, { text: text.slice(from), match: false }]
        : parts;
}
