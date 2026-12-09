/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { t } from '@/i18n/strings';
import { parseHours } from '@/lib/hours';
import { parseMinor } from '@/lib/money';

export type PlanValues = {
    planned_minutes?: number | null;
    planned_cost_minor?: number | null;
};

/**
 * Planned hours and planned cost of the work package dialog (S-0942) as the
 * server takes them: whole minutes and minor units. Text that cannot be read
 * is an error of its field and is never sent, so the server never reads it
 * as minutes or minor units. The planned cost only for those who may see cost.
 */
export function readPlan(
    hours: string,
    cost: string,
    currency: string,
    withCost: boolean,
): { values: PlanValues; errors: Record<string, string> } {
    const errors: Record<string, string> = {};
    const minutes = hours.trim() === '' ? null : parseHours(hours);
    const minor = cost.trim() === '' ? null : parseMinor(cost, currency);

    if (minutes === null && hours.trim() !== '') {
        errors.planned_minutes = t('projects:errors.planned_hours');
    }

    if (withCost && minor === null && cost.trim() !== '') {
        errors.planned_cost_minor = t('projects:errors.planned_cost');
    }

    if (Object.keys(errors).length > 0) {
        return { values: {}, errors };
    }

    return {
        values: {
            planned_minutes: minutes,
            ...(withCost ? { planned_cost_minor: minor } : {}),
        },
        errors,
    };
}
