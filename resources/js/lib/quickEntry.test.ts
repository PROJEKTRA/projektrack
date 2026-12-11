/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

import { expect, it } from 'vitest';
import { readQuickEntry } from './quickEntry';

it.each([
    ['1:30 web site', 90, 'web site'],
    ['1,5 web', 90, 'web'],
    ['2h web', 120, 'web'],
    ['2 web', 120, 'web'],
    ['0:15', 15, ''],
    // No time: numbers of tasks and invoices, words, too much.
    ['42', null, '42'],
    ['2026-0012', null, '2026-0012'],
    ['99 web', null, '99 web'],
    ['0 web', null, '0 web'],
    ['h web', null, 'h web'],
    ['', null, ''],
])('reads %j', (text, minutes, words) => {
    expect(readQuickEntry(text)).toEqual({ minutes, words });
});
