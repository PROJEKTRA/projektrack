/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

type Entry = {
    /** The module that has it. */
    module: string;
    /** String with its name. */
    name: string;
    /** Modules for which the next step has a text of its own, the best first; '' is the text for all. */
    next: string[];
};

/** What the box beside a title can explain (S-2116). The texts are in core:what, word for word as in the guide of terms. */
export const THINGS = {
    client: {
        module: 'crm',
        name: 'crm:kind.customer',
        next: ['quotes', 'projects'],
    },
    prospect: {
        module: 'crm',
        name: 'crm:kind.prospect',
        next: ['quotes'],
    },
    quote: { module: 'quotes', name: 'quotes:document.quote', next: [''] },
    contract: {
        module: 'projects',
        name: 'projects:field.contract',
        next: [''],
    },
    project: {
        module: 'projects',
        name: 'core:audit.object.projects',
        next: ['timesheets', ''],
    },
    task: {
        module: 'work',
        name: 'core:audit.object.issues',
        next: ['timesheets', ''],
    },
    request: {
        module: 'servicedesk',
        name: 'core:what.request.name',
        next: [''],
    },
    rating: {
        module: 'servicedesk',
        name: 'core:what.rating.name',
        next: [''],
    },
    product: {
        module: 'product',
        name: 'core:audit.object.products',
        next: [''],
    },
    time: { module: 'timesheets', name: 'timesheets:title', next: [''] },
    planned: { module: 'planning', name: 'planning:plan.title', next: [''] },
    capacity: {
        module: 'planning',
        name: 'planning:capacity.title',
        next: [''],
    },
    expense: {
        module: 'expenses',
        name: 'core:audit.object.expenses',
        next: [''],
    },
    report: {
        module: 'service_reports',
        name: 'service_reports:document.title',
        next: ['invoices', ''],
    },
    signoff: { module: 'signoff', name: 'signoff:title', next: ['invoices'] },
    invoice: { module: 'invoices', name: 'invoices:kind.invoice', next: [''] },
    down_payment: {
        module: 'invoices',
        name: 'invoices:document.down_payment',
        next: [''],
    },
    cancellation: {
        module: 'invoices',
        name: 'invoices:document.cancellation',
        next: [''],
    },
    credit_note: {
        module: 'invoices',
        name: 'invoices:document.credit_note',
        next: [''],
    },
    incoming: {
        module: 'einvoice_inbound',
        name: 'core:audit.object.incoming_invoices',
        next: [''],
    },
    reminder: {
        module: 'dunning',
        name: 'core:audit.object.dunning_notices',
        next: [''],
    },
    rate: {
        module: 'rates',
        name: 'core:audit.object.rate_rules',
        next: [''],
    },
    initiative: {
        module: 'product',
        name: 'product:initiative.title',
        next: [''],
    },
    target: {
        module: 'servicedesk',
        name: 'servicedesk:targets.list',
        next: [''],
    },
    approval: {
        module: 'automation_pro',
        name: 'automation_pro:approvals.title',
        next: [''],
    },
    revenue: {
        module: 'controlling',
        name: 'controlling:revenue.title',
        next: [''],
    },
    margin: { module: 'rates', name: 'rates:margin.title', next: [''] },
    earned: {
        module: 'controlling',
        name: 'controlling:earned.earned_value',
        next: [''],
    },
} satisfies Record<string, Entry>;

export type Thing = keyof typeof THINGS;

/** What is mixed up: for each side, the module that has the other one. */
const PAIRS: Record<string, Partial<Record<Thing, string>>> = {
    prospect_client: { prospect: 'crm', client: 'crm' },
    quote_confirmation: { quote: 'quotes' },
    quote_contract: { quote: 'projects', contract: 'quotes' },
    project_product: { project: 'product', product: 'projects' },
    package_task: { task: 'projects' },
    task_request: { task: 'servicedesk', request: 'work' },
    report_invoice: { report: 'invoices', invoice: 'service_reports' },
    cancellation_credit: { cancellation: 'invoices', credit_note: 'invoices' },
    expense_incoming: { expense: 'einvoice_inbound', incoming: 'expenses' },
    budget_rate: { rate: 'projects' },
    goal_initiative: { initiative: 'product' },
    target_due: { target: 'work' },
    approval_signoff: { approval: 'signoff' },
    revenue_payment: { revenue: 'invoices' },
    revenue_expected: { revenue: 'controlling' },
    revenue_margin: { margin: 'controlling' },
    earned_revenue: { earned: 'controlling' },
};

/** The strings about a thing, without what belongs to a module the company does not have. */
export function whatIs(
    thing: Thing,
    modules: string[],
): { name: string; is: string; next: string | null; not: string[] } {
    const { name, next }: Entry = THINGS[thing];
    const step = next.find((m) => m === '' || modules.includes(m));

    return {
        name,
        is: `core:what.${thing}.is`,
        next:
            step === undefined
                ? null
                : `core:what.${thing}.next${step && `_${step}`}`,
        not: Object.entries(PAIRS)
            .filter(([, sides]) => modules.includes(sides[thing] ?? ''))
            .map(([pair]) => `core:what.vs.${pair}`),
    };
}
