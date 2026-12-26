/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

/** An amount as typed, in minor units; what is none stays as typed, so that the server names the mistake. */
export function minor(text: string): number | string | null {
    const match = /^(\d{1,10})(?:[.,](\d{1,2}))?$/.exec(text.trim());

    return text === ''
        ? null
        : match
          ? Number(match[1]) * 100 + Number((match[2] ?? '').padEnd(2, '0'))
          : text;
}
