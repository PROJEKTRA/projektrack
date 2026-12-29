/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { formatDay } from '@/i18n/formats';
import { showDecimal } from '@/lib/decimal';
import type { CustomField } from './types';

/** What stands in own fields, as a form edits it: text for each, empty where there is none. */
export function fieldValues(
    fields: CustomField[] | undefined,
    values: Record<string, string> | undefined,
): Record<string, string> {
    return Object.fromEntries(
        (fields ?? []).map((f) => [f.id, values?.[f.id] ?? '']),
    );
}

/** A value of an own field as it is shown (BL-052): a date and a number in the regional format, the rest as it is stored. */
export function fieldText(
    field: CustomField,
    values: Record<string, string> | undefined,
): string {
    const value = values?.[field.id];

    if (!value) {
        return '';
    }

    return field.type === 'date'
        ? formatDay(value)
        : field.type === 'number'
          ? showDecimal(value)
          : value;
}
