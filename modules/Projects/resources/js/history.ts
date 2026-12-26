/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { t } from '@/i18n/strings';

/** One change in the history of a project (BL-056); a field is null where the reader may not see it. */
export type HistoryEntry = {
    seq: number;
    occurred_at: string;
    actor: { type: string; id: string | null; name: string | null };
    action:
        'created' | 'updated' | 'pasted' | 'paste_undone' | 'fields_changed';
    object: {
        type: 'project' | 'contract' | 'work_package';
        id: string;
        label: string | null;
    };
    fields: (string | null)[];
};

/** The label of each action the history may show; the server sends no other (BL-102). */
const ACTIONS: Record<HistoryEntry['action'], string> = {
    created: 'projects:history.created',
    updated: 'projects:history.updated',
    pasted: 'projects:history.pasted',
    paste_undone: 'projects:history.paste_undone',
    fields_changed: 'projects:history.fields_changed',
};

/** The existing label of each field the history may name. */
const LABELS: Record<string, string> = {
    name: 'projects:field.name',
    company_id: 'projects:field.company',
    status: 'projects:field.status',
    billing_model: 'projects:field.billing_model',
    start_date: 'projects:field.start_date',
    end_date: 'projects:field.end_date',
    budget_minutes: 'projects:field.budget_hours',
    budget_minor: 'projects:field.budget',
    budget_warnings: 'projects:field.budget_warnings',
    currency: 'projects:field.currency',
    amber_percent: 'projects:field.amber_percent',
    number: 'projects:field.number',
    contract_type: 'projects:field.contract_type',
    rounding_minutes: 'projects:field.rounding',
    minimum_minutes: 'projects:field.minimum',
    planned_minutes: 'projects:field.planned_hours',
    planned_cost_minor: 'projects:figures.planned_cost',
    percent_complete: 'projects:history.field.percent_complete',
    billable: 'projects:field.billable',
    service_category: 'projects:field.category',
    contract_id: 'projects:field.contract',
    owner_id: 'projects:field.owner',
    assignee_ids: 'projects:field.assignees',
    role_ids: 'projects:field.roles',
    role_quotas: 'projects:field.role_quotas',
};

/** What happened, in words; an action not known here is shown as a change. */
export function actionLabel(action: string): string {
    return t(ACTIONS[action as HistoryEntry['action']] ?? ACTIONS.updated);
}

/** The name a person reads for a field; a field not known here is shown as a restricted one. */
export function fieldLabel(field: string): string {
    return t(LABELS[field] ?? 'projects:history.restricted');
}
