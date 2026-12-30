/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

import type { HealthReason } from './types';

/** A light that no budget made amber or red is not called by the budget (S-1921). */
export const byOther = (reasons: HealthReason[] | undefined): boolean =>
    !!reasons?.length &&
    !reasons.some((r) => r.rule === 'hours' || r.rule === 'budget');
