/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { formatDay } from '@/i18n/formats';
import type { CustomField } from './types';

/** A value of an own field as it is shown (BL-052): a date in the regional format, the rest as it is stored. */
export function fieldText(
    field: CustomField,
    values: Record<string, string> | undefined,
): string {
    const value = values?.[field.id];

    return !value ? '' : field.type === 'date' ? formatDay(value) : value;
}
