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
