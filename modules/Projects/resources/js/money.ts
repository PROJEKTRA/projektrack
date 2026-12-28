/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

import { parseMinor } from '@/lib/money';

/** An amount as typed, in minor units; what is none stays as typed, so that the server names the mistake. */
export function minor(text: string, currency: string): number | string | null {
    return text === '' ? null : (parseMinor(text, currency) ?? text);
}
