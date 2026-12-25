/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

import { t } from '@/i18n/strings';
import { formatHours } from '@/lib/hours';

/** The working days of a week with their hours, from minutes of Monday to Sunday. */
export function week(minutes: number[]): string {
    return minutes
        .map((m, i) =>
            m > 0 ? `${t(`absences:time.day.${i + 1}`)} ${formatHours(m)}` : '',
        )
        .filter(Boolean)
        .join(', ');
}
