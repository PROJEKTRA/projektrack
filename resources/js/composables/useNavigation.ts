/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

import AiController from '@/actions/Modules/Ai/Http/AiController';
import RuleController from '@/actions/Modules/Automation/Http/RuleController';
import { usePage } from '@inertiajs/vue3';
import {
    BadgeCheck,
    BellRing,
    Blocks,
    Building2,
    CalendarCheck,
    CalendarDays,
    Clock,
    Coins,
    FileText,
    FolderKanban,
    Handshake,
    Inbox,
    KeyRound,
    Languages,
    LayoutGrid,
    ListChecks,
    ListTodo,
    Palette,
    Receipt,
    ReceiptText,
    ScrollText,
    Settings,
    Sparkles,
    Stethoscope,
    Users,
    Webhook,
    Workflow,
    Zap,
} from '@lucide/vue';
import { computed } from 'vue';
import IntegrationController from '@/actions/App/Http/Controllers/Admin/IntegrationController';
import LanguageController from '@/actions/App/Http/Controllers/Admin/LanguageController';
import AuditController from '@/actions/App/Http/Controllers/Admin/AuditController';
import BrandController from '@/actions/App/Http/Controllers/Admin/BrandController';
import DoctorController from '@/actions/App/Http/Controllers/Admin/DoctorController';
import LicenseController from '@/actions/App/Http/Controllers/Admin/LicenseController';
import ModuleController from '@/actions/App/Http/Controllers/Admin/ModuleController';
import SettingsController from '@/actions/App/Http/Controllers/Admin/SettingsController';
import AbsenceController from '@/actions/Modules/Absences/Http/AbsenceController';
import CompanyController from '@/actions/Modules/Crm/Http/CompanyController';
import ProjectController from '@/actions/Modules/Projects/Http/ProjectController';
import ApprovalController from '@/actions/Modules/Timesheets/Http/ApprovalController';
import PeriodController from '@/actions/Modules/Timesheets/Http/PeriodController';
import TimesheetController from '@/actions/Modules/Timesheets/Http/TimesheetController';
import ExpenseController from '@/actions/Modules/Expenses/Http/ExpenseController';
import RateController from '@/actions/Modules/Rates/Http/RateController';
import QuoteController from '@/actions/Modules/Quotes/Http/QuoteController';
import InvoiceController from '@/actions/Modules/Invoices/Http/InvoiceController';
import ReportController from '@/actions/Modules/ServiceReports/Http/ReportController';
import IssueController from '@/actions/Modules/Work/Http/IssueController';
import WorkflowController from '@/actions/Modules/Workflow/Http/WorkflowController';
import UserController from '@/actions/App/Http/Controllers/Admin/UserController';
import { t } from '@/i18n/strings';
import { dashboard } from '@/routes';
import type { NavItem } from '@/types';

import type { ComputedRef } from 'vue';

/** The pages of the sidebar and the command palette: what the person may open; the server checks every action again. */
export function useNavigation(): ComputedRef<NavItem[]> {
    const page = usePage();

    return computed<NavItem[]>(() => {
        const permissions = page.props.auth.permissions ?? [];
        const anywhere = page.props.auth.permissionsAnywhere ?? [];

        return [
            {
                title: t('core:nav.dashboard'),
                href: dashboard(),
                icon: LayoutGrid,
            },
            ...(permissions.includes('crm.view')
                ? [
                      {
                          title: t('crm:title'),
                          href: CompanyController.index(),
                          icon: Building2,
                      },
                  ]
                : []),
            ...(anywhere.includes('projects.view') ||
            permissions.includes('projects.create')
                ? [
                      {
                          title: t('projects:title'),
                          href: ProjectController.index(),
                          icon: FolderKanban,
                      },
                  ]
                : []),
            ...(anywhere.includes('work.view')
                ? [
                      {
                          title: t('work:title'),
                          href: IssueController.index(),
                          icon: ListTodo,
                      },
                  ]
                : []),
            ...(permissions.includes('workflow.view')
                ? [
                      {
                          title: t('workflow:title'),
                          href: WorkflowController.index(),
                          icon: Workflow,
                      },
                  ]
                : []),
            ...(permissions.includes('automation_pro.connections.manage')
                ? [
                      {
                          title: t('automation_pro:connections.title'),
                          href: '/automation/connections',
                          icon: Webhook,
                      },
                  ]
                : []),
            ...(anywhere.includes('automation.view')
                ? [
                      {
                          title: t('automation:title'),
                          href: RuleController.index(),
                          icon: Zap,
                      },
                  ]
                : []),
            ...(permissions.includes('timesheets.view')
                ? [
                      {
                          title: t('timesheets:title'),
                          href: TimesheetController.index(),
                          icon: Clock,
                      },
                  ]
                : []),
            ...(anywhere.includes('timesheets.approve')
                ? [
                      {
                          title: t('timesheets:approvals.title'),
                          href: ApprovalController.index(),
                          icon: ListChecks,
                      },
                  ]
                : []),
            ...(permissions.includes('timesheets.lock_period')
                ? [
                      {
                          title: t('timesheets:periods.title'),
                          href: PeriodController.index(),
                          icon: CalendarCheck,
                      },
                  ]
                : []),
            ...(permissions.includes('absences.request')
                ? [
                      {
                          title: t('absences:title'),
                          href: AbsenceController.index(),
                          icon: CalendarDays,
                      },
                  ]
                : []),
            ...(permissions.includes('expenses.view')
                ? [
                      {
                          title: t('expenses:title'),
                          href: ExpenseController.index(),
                          icon: Receipt,
                      },
                  ]
                : []),
            ...(permissions.includes('dunning.view')
                ? [
                      {
                          title: t('dunning:title'),
                          href: '/dunning',
                          icon: BellRing,
                      },
                  ]
                : []),
            ...(permissions.includes('einvoice_inbound.view')
                ? [
                      {
                          title: t('einvoice_inbound:title'),
                          href: '/incoming-invoices',
                          icon: Inbox,
                      },
                  ]
                : []),
            ...(permissions.includes('rates.manage')
                ? [
                      {
                          title: t('rates:title'),
                          href: RateController.index(),
                          icon: Coins,
                      },
                  ]
                : []),
            ...(anywhere.includes('service_reports.view')
                ? [
                      {
                          title: t('service_reports:title'),
                          href: ReportController.index(),
                          icon: FileText,
                      },
                  ]
                : []),
            ...(anywhere.includes('signoff.request')
                ? [
                      {
                          title: t('signoff:title'),
                          href: '/signoffs',
                          icon: BadgeCheck,
                      },
                  ]
                : []),
            ...(permissions.includes('quotes.view')
                ? [
                      {
                          title: t('quotes:title'),
                          href: QuoteController.index(),
                          icon: Handshake,
                      },
                  ]
                : []),
            ...(permissions.includes('invoices.view')
                ? [
                      {
                          title: t('invoices:title'),
                          href: InvoiceController.index(),
                          icon: ReceiptText,
                      },
                  ]
                : []),
            ...(permissions.includes('licensing.view')
                ? [
                      {
                          title: t('licensing:title'),
                          href: '/licensing',
                          icon: KeyRound,
                      },
                  ]
                : []),
            ...(permissions.includes('core.users.manage')
                ? [
                      {
                          title: t('core:nav.users'),
                          href: UserController.index(),
                          icon: Users,
                      },
                  ]
                : []),
            ...(permissions.includes('core.audit.view')
                ? [
                      {
                          title: t('core:nav.audit'),
                          href: AuditController.index(),
                          icon: ScrollText,
                      },
                  ]
                : []),
            ...(permissions.includes('ai.settings.manage')
                ? [
                      {
                          title: t('ai:title'),
                          href: AiController.index(),
                          icon: Sparkles,
                      },
                  ]
                : []),
            ...(permissions.includes('core.strings.customize')
                ? [
                      {
                          title: t('core:nav.languages'),
                          href: LanguageController.index(),
                          icon: Languages,
                      },
                  ]
                : []),
            ...(permissions.includes('core.branding.manage')
                ? [
                      {
                          title: t('core:nav.brand'),
                          href: BrandController.edit(),
                          icon: Palette,
                      },
                  ]
                : []),
            ...(page.props.licenseAccess
                ? [
                      {
                          title: t('core:nav.license'),
                          href: LicenseController.show(),
                          icon: KeyRound,
                      },
                  ]
                : []),
            // Operator administrators only; the server sends null to everyone else.
            ...(page.props.doctorAlerts !== null &&
            page.props.doctorAlerts !== undefined
                ? [
                      {
                          title: t('core:nav.doctor'),
                          href: DoctorController.index(),
                          icon: Stethoscope,
                      },
                  ]
                : []),
            ...(permissions.includes('core.settings.manage')
                ? [
                      {
                          title: t('core:integrations.title'),
                          href: IntegrationController.index(),
                          icon: Webhook,
                      },
                  ]
                : []),
            ...(permissions.includes('core.modules.manage')
                ? [
                      {
                          title: t('core:nav.modules'),
                          href: ModuleController.index(),
                          icon: Blocks,
                      },
                  ]
                : []),
            ...(permissions.includes('core.settings.manage')
                ? [
                      {
                          title: t('core:nav.admin_settings'),
                          href: SettingsController.index(),
                          icon: Settings,
                      },
                  ]
                : []),
        ];
    });
}
