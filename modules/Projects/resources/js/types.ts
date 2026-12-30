/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
export type Option = { value: string; text: string };

/** An own field of the company on its projects (BL-052), work packages or contracts. */
export type CustomField = {
    id: string;
    name: string;
    type: string;
    options: string[];
    required: boolean;
    restricted: boolean;
    in_list: boolean;
};

/** Why a light is not green (S-1921); the rule is null when the person may not see it. */
export type HealthReason = {
    rule: string | null;
    percent?: number;
    /** Something has no value yet: it is this much or more. */
    at_least?: boolean;
    /** The limit that was passed, and on which side of it the figure is. */
    limit?: number;
    side?: 'from' | 'above' | 'below';
    name?: string;
    days?: number;
};

export type ProjectRow = {
    id: string;
    number: string;
    name: string;
    company: string;
    status: string;
    billing_model: string;
    /** The hour budget and the health only for those who may see the budget (BL-124). */
    budget_minutes?: number | null;
    booked_minutes: number;
    health?: 'green' | 'amber' | 'red';
    health_reasons?: HealthReason[];
    health_unknown?: string[];
    /** What stands in the own fields the user may see, by field id. */
    fields?: Record<string, string>;
};

/** A project in the portfolio (BL-053); budget_used is missing for those who may not see the budget. */
export type PortfolioRow = {
    id: string;
    number: string;
    name: string;
    status: string;
    company: string;
    lead: { id: string; name: string } | null;
    health?: 'green' | 'amber' | 'red';
    health_reasons?: HealthReason[];
    health_unknown?: string[];
    planned_minutes: number | null;
    booked_minutes: number;
    budget_used?: number | null;
    milestone: { name: string; due_date: string } | null;
    fields: Record<string, string>;
};

export type PortfolioGroup = {
    key: string | null;
    label: string;
    rows: PortfolioRow[];
    sum: {
        projects: number;
        planned_minutes: number;
        booked_minutes: number;
        budget_used?: number;
    };
};

/** Hours of a job role, or of the whole contract without one, in the month, the quarter or the contract of today. */
export type RoleQuota = {
    job_role_id: string | null;
    role: string;
    period: string;
    minutes: number;
    used_minutes: number;
    /** Booked and not approved yet; of a whole contract only. */
    waiting_minutes: number | null;
    left_minutes: number;
    /** The contract starts within this period. */
    part: boolean;
};

export type ContractData = {
    id: string;
    number: string;
    contract_type: string;
    status: string;
    start_date: string | null;
    end_date: string | null;
    /** Only for those who may see the budget (BL-124). */
    budget_minutes?: number | null;
    /** At which percentages the budgets warn; for the same people. */
    budget_warnings?: number[];
    /** In the currency of the project, only for who may see values as well (S-1826). */
    budget_minor?: number | null;
    /** Null: as the client (S-1836). */
    rounding_minutes: number | null;
    minimum_minutes: number | null;
    /** What stands in the own fields the user may see, by field id. */
    fields?: Record<string, string>;
    /** Hours of job roles, for who may see the budget (S-1841). */
    quotas?: RoleQuota[];
    /** Why it offers none of these hours today; for the same people. */
    not_running?: {
        why: 'ended' | 'closed' | 'not_started';
        on: string | null;
    } | null;
    totals?: ContractTotals;
    /** Where the monthly invoice of a retainer contract is set up (S-1722). */
    invoice_url?: string | null;
    /** The hourly rates in force, for who manages them (S-1721). */
    rates?: {
        rows: {
            role: string;
            rate: string;
            currency: string;
            level: string;
        }[];
        add_url: string;
    } | null;
};

/**
 * Totals of a contract (S-0944, S-0945): whole minutes, money in minor units
 * of the project currency. Values and invoiced figures only arrive for those
 * who may see them.
 */
export type ContractTotals = {
    approved_minutes: number;
    billable_minutes: number;
    budget_minutes?: number | null;
    remaining_minutes?: number | null;
    /** Only where the contract has a budget of money. */
    budget_minor?: number;
    used_minor?: number;
    left_minor?: number;
    expenses_minor?: number;
    expenses_not_counted?: number;
    invoiced_minutes?: number;
    not_invoiced_minutes?: number;
    sales_minor?: number;
    without_sales?: number;
    invoiced_sales_minor?: number;
    not_invoiced_sales_minor?: number;
    /** Invoiced entries without a value in the project currency. */
    invoiced_without_sales?: number;
    planned_cost_minor?: number | null;
    /** Work packages of the contract without a planned cost. */
    without_planned_cost?: number;
    cost_minor?: number;
    without_cost?: number;
    /** Invoices of suppliers booked on it. */
    purchased_minor?: number;
    /** Only for who sees what it is made of; null where a part of it is not known (S-1828). */
    margin_minor?: number | null;
    margin_percent?: number | null;
    /** 1: from what was invoiced so far, as at a fixed price; 0: from the value of the time. */
    margin_from_invoices?: number;
    invoiced_net_minor?: number;
    /** Issued invoices of the project that name no contract of it. */
    invoices_left_out?: number;
};

export type PackageData = {
    id: string;
    parent_id: string | null;
    contract_id: string | null;
    wbs_code: string;
    name: string;
    status: string;
    planned_minutes: number | null;
    billable: boolean;
    service_category: string | null;
    category_name?: string | null;
    start_date: string | null;
    end_date: string | null;
    booked_minutes: number;
    percent_complete: number;
    owner_id: string | null;
    assignee_ids: string[];
    /** Work roles the package is assigned to (S-1710). */
    role_ids: string[];
    /** What stands in the own fields the user may see, by field id. */
    fields?: Record<string, string>;
    /** Plan against actual (S-0942); values only for those who may see them. */
    approved_minutes?: number;
    billable_minutes?: number;
    sales_minor?: number;
    without_sales?: number;
    planned_cost_minor?: number | null;
    cost_minor?: number;
    without_cost?: number;
    /** Invoices of suppliers booked on it. */
    purchased_minor?: number;
    /** Only for who sees what it is made of; null where a part of it is not known (S-1828). */
    margin_minor?: number | null;
    margin_percent?: number | null;
    /** Only a package with sub-packages: its figures with those of every package below it (P-5). */
    including_children?: PackageTotals;
};

/**
 * Figures of a work package with its sub-packages (P-5): whole minutes, money
 * in minor units of the project currency, values only for those who may see them.
 */
export type PackageTotals = {
    planned_minutes: number | null;
    booked_minutes: number;
    approved_minutes?: number;
    billable_minutes?: number;
    sales_minor?: number;
    without_sales?: number;
    planned_cost_minor?: number | null;
    /** Packages without a planned cost, left out of it. */
    without_planned_cost?: number;
    cost_minor?: number;
    without_cost?: number;
    /** Invoices of suppliers booked on it. */
    purchased_minor?: number;
    /** Only for who sees what it is made of; null where a part of it is not known (S-1828). */
    margin_minor?: number | null;
    margin_percent?: number | null;
    /** Against the plan (S-1917): null until the work is done or above its plan. */
    deviation_minutes?: number | null;
    deviation_percent?: number | null;
    /** Left of the plan while it is not left. */
    left_minutes?: number | null;
    /** Of the time and of what was bought. */
    cost_total_minor?: number;
    deviation_cost_minor?: number | null;
    deviation_cost_percent?: number | null;
};

/** The project as a whole (S-1917). */
export type WholeProject = PackageTotals & {
    percent_complete: number;
    /** Expenses nobody passes on, and the part of them that counts as cost. */
    own_expenses_minor?: number;
    own_expenses_counted_minor?: number;
    own_expenses_other?: number;
    own_expenses_missing?: number;
    /** 1: an agreed price without a contract, so the income is not known. */
    without_contract?: number;
    /** Value of time by the hour and what was invoiced of agreed prices; null where a part is not known. */
    income_minor?: number | null;
    unpriced_minutes?: number;
    invoices_left_out?: number;
    budget_minor?: number;
    used_minor?: number;
    left_minor?: number;
    expenses_minor?: number;
    expenses_not_counted?: number;
};

export type ProjectDetails = ProjectRow & {
    /** Where to set a rate while none can price the hours of the project (S-1831). */
    rate_missing?: string | null;
    company_id: string;
    currency: string;
    /** What a contract that is "as the client" takes (S-1836). */
    client_rounding: { rounding: number; minimum: number } | null;
    amber_percent: number;
    start_date: string | null;
    end_date: string | null;
    budget_minor?: number | null;
    members: {
        id: string;
        user_id: string;
        name: string;
        role: string;
        left_on: string | null;
    }[];
    contracts: ContractData[];
    work_packages: PackageData[];
    totals: WholeProject;
    /** What the order was, so a move over that of somebody else is refused. */
    wbs_seen: string;
};

export type ProjectFormMeta = {
    companies: Option[];
    billingModels: string[];
    statuses: string[];
    currency: string;
    /** The own fields the user may see. */
    fields?: CustomField[];
    packageFields?: CustomField[];
    contractFields?: CustomField[];
    can: {
        edit: boolean;
        copy?: boolean;
        fields?: boolean;
        money: boolean;
        members: boolean;
        contracts: boolean;
        wbs: boolean;
        cost?: boolean;
        /** Whether values may be seen: the budget of money of a contract. */
        sales?: boolean;
        /** A rule counts the budget of money, and the person may not see what is held against it. */
        budget_locked?: boolean;
    };
};

export type MilestoneData = {
    name: string;
    work_package_id: string | null;
    status: string;
    billing_relevant: boolean;
};

export type TemplateCard = {
    key: string;
    own: boolean;
    name: string;
    description: string;
    category: string;
    billing_model: string;
    packages: string[];
    milestones: number;
    tasks: number;
    rules: number;
    /** Length in working days. */
    days: number;
    /** People it asks for, by role (S-1806). */
    team: { role: string; name: string; count: number }[];
};

/** What must be settled at the start of a project (S-1805). */
export type Kickoff = {
    closed: boolean;
    points: {
        id: string;
        text: string;
        done_at: string | null;
        done_by: string | null;
    }[];
};
