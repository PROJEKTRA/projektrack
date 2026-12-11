/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

import { usePage } from '@inertiajs/vue3';

/** Key of a text about mileage, in miles where the company is in the United States. */
export function inMiles(key: string): string {
    return key.endsWith('.mileage') &&
        usePage<{ country?: string | null }>().props.country === 'US'
        ? `${key}_mi`
        : key;
}
