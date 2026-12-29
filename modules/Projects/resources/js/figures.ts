/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { formatMoney, formatNumber } from '@/i18n/formats';
import { t } from '@/i18n/strings';
import { formatHours } from '@/lib/hours';
import type { PackageTotals } from './types';

export type Figure = {
    key: string;
    label: string;
    value: string;
    alert?: boolean;
};

/**
 * Billable time or value of a contract not yet invoiced (S-0945). Below zero
 * more was invoiced than is approved now, for example after a correction:
 * that is invoiced too much and to be credited, shown as a positive amount
 * under its own label, as the budget switches to "Over budget".
 */
export function invoiceBalance(
    kind: 'time' | 'value',
    amount: number,
): {
    key: 'not_invoiced' | 'not_invoiced_value' | 'credit' | 'credit_value';
    amount: number;
    alert: boolean;
} {
    if (amount < 0) {
        return {
            key: kind === 'time' ? 'credit' : 'credit_value',
            amount: -amount,
            alert: true,
        };
    }

    return {
        key: kind === 'time' ? 'not_invoiced' : 'not_invoiced_value',
        amount,
        alert: false,
    };
}

/** In the place of cost and margin while they would tell what one person costs (S-2038). */
export function fewPeople(): Figure {
    return {
        key: 'few_people',
        label: t('projects:figures.cost_and_margin'),
        value: t('projects:figures.few_people'),
    };
}

/** "+4:00 h (+10%)": how far something is from the plan; the sign says the direction, not the color. */
function away(amount: string, value: number, percent?: number | null): string {
    const signed = `${value > 0 ? '+' : value < 0 ? '-' : ''}${amount}`;

    return percent == null
        ? signed
        : t('projects:figures.margin_of', {
              amount: signed,
              percent: `${percent > 0 ? '+' : ''}${formatNumber(percent)}`,
          });
}

/** Hours above or below the plan once the work is done or above it, before that what is left (S-1917). */
export function againstPlan(
    row: Pick<
        PackageTotals,
        'deviation_minutes' | 'deviation_percent' | 'left_minutes'
    >,
): Figure[] {
    if (row.deviation_minutes != null) {
        return [
            {
                key: 'deviation',
                label: t('projects:figures.deviation'),
                value: away(
                    t('projects:hours', {
                        booked: formatHours(Math.abs(row.deviation_minutes)),
                    }),
                    row.deviation_minutes,
                    row.deviation_percent,
                ),
                alert: row.deviation_minutes > 0,
            },
        ];
    }

    return row.left_minutes
        ? [
              {
                  key: 'plan_left',
                  label: t('projects:figures.plan_left'),
                  value: t('projects:hours', {
                      booked: formatHours(row.left_minutes),
                  }),
              },
          ]
        : [];
}

/** The same for the cost, of the time and of what was bought. */
export function costAgainstPlan(
    row: Pick<PackageTotals, 'deviation_cost_minor' | 'deviation_cost_percent'>,
    currency: string,
): Figure[] {
    return row.deviation_cost_minor == null
        ? []
        : [
              {
                  key: 'deviation_cost',
                  label: t('projects:figures.deviation_cost'),
                  value: away(
                      formatMoney(Math.abs(row.deviation_cost_minor), currency),
                      row.deviation_cost_minor,
                      row.deviation_cost_percent,
                  ),
                  alert: row.deviation_cost_minor > 0,
              },
          ];
}
