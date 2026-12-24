// Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
// SPDX-License-Identifier: AGPL-3.0-only
import { formatDay } from '@/i18n/formats';
import { t } from '@/i18n/strings';
import type { Named } from './types';

/** A choice by name; who is away today says until when (PRD-ABS-08). */
export function choiceName(x: Named): string {
    return x.away
        ? t('work:away_until', { name: x.name, date: formatDay(x.away) })
        : x.name;
}

/** Without capitals and marks, so "hodzic" finds "Hodžić". */
function plain(text: string): string {
    return text
        .normalize('NFD')
        .replace(/\p{M}/gu, '')
        .toLowerCase()
        .replaceAll('đ', 'd');
}

/** The "@" being typed before the cursor and who fits it (S-1755): their name replaces from..to. */
export function naming(
    text: string,
    caret: number,
    people: Named[],
): { from: number; to: number; offers: Named[] } {
    const before = text.slice(0, caret);
    const from = before.lastIndexOf('@');
    const typed = before.slice(from + 1);
    const none = { from: caret, to: caret, offers: [] };

    // An address such as info@example.test names nobody.
    if (
        from < 0 ||
        typed.includes('\n') ||
        /[\p{L}\p{N}]/u.test(before.charAt(from - 1))
    ) {
        return none;
    }

    const word = plain(typed);
    const done = people.some((p) => `${plain(p.name)} ` === word);

    return done
        ? none
        : {
              from,
              to: caret,
              offers: people
                  .filter(
                      (p) =>
                          p.told !== false &&
                          ` ${plain(p.name)}`.includes(` ${word}`),
                  )
                  .slice(0, 8),
          };
}
