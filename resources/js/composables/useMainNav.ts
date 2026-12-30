/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import AiController from '@/actions/Modules/Ai/Http/AiController';
import RuleController from '@/actions/Modules/Automation/Http/RuleController';
import { usePage } from '@inertiajs/vue3';
import {
    Bell,
    BadgeCheck,
    BellRing,
    Blocks,
    Bot,
    BriefcaseBusiness,
    Building2,
    CalendarCheck,
    CalendarDays,
    CalendarRange,
    ChartColumn,
    Clock,
    CloudDownload,
    Coins,
    FileText,
    FolderKanban,
    Globe,
    Handshake,
    Headset,
    Inbox,
    Landmark,
    KeyRound,
    Languages,
    LayoutGrid,
    ListChecks,
    ListTodo,
    Package,
    Palette,
    UserRound,
    Receipt,
    ReceiptText,
    ScrollText,
    ShieldCheck,
    Settings,
    Share2,
    Sparkles,
    SquareTerminal,
    Stethoscope,
    UserCog,
    Users,
    Wallet,
    Webhook,
    Workflow,
    Zap,
    Table2,
} from '@lucide/vue';
import { computed } from 'vue';
import NotificationController from '@/actions/App/Http/Controllers/NotificationController';
import IntegrationController from '@/actions/App/Http/Controllers/Admin/IntegrationController';
import LanguageController from '@/actions/App/Http/Controllers/Admin/LanguageController';
import AuditController from '@/actions/App/Http/Controllers/Admin/AuditController';
import BrandController from '@/actions/App/Http/Controllers/Admin/BrandController';
import DoctorController from '@/actions/App/Http/Controllers/Admin/DoctorController';
import SignInNetworkController from '@/actions/App/Http/Controllers/Admin/SignInNetworkController';
import UpdateController from '@/actions/App/Http/Controllers/Admin/UpdateController';
import AddressController from '@/actions/App/Http/Controllers/Admin/AddressController';
import ExternalSharingController from '@/actions/App/Http/Controllers/Admin/ExternalSharingController';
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
import WorkRoleController from '@/actions/Modules/Rates/Http/WorkRoleController';
import QuoteController from '@/actions/Modules/Quotes/Http/QuoteController';
import InvoiceController from '@/actions/Modules/Invoices/Http/InvoiceController';
import ReportController from '@/actions/Modules/ServiceReports/Http/ReportController';
import IssueController from '@/actions/Modules/Work/Http/IssueController';
import WorkflowController from '@/actions/Modules/Workflow/Http/WorkflowController';
import RoleController from '@/actions/App/Http/Controllers/Admin/RoleController';
import UserController from '@/actions/App/Http/Controllers/Admin/UserController';
import { t } from '@/i18n/strings';
import { dashboard } from '@/routes';
import { edit as appearance } from '@/routes/appearance';
import { edit as profile } from '@/routes/profile';
import { edit as security } from '@/routes/security';
import type { NavItem } from '@/types';

/** Entries of the main menu the person may open; the server checks every action again. */
export function useMainNav() {
    const page = usePage();

    return computed<NavItem[]>(() => {
        const permissions = page.props.auth.permissions ?? [];
        const anywhere = page.props.auth.permissionsAnywhere ?? [];

        const items: NavItem[] = [
            {
                title: t('core:nav.dashboard'),
                href: dashboard(),
                icon: LayoutGrid,
            },
            // Only where AI is set up for it and the person may use it (S-1723).
            ...(page.props.commandWindow
                ? [
                      {
                          title: t('command_window:title'),
                          group: 'work' as const,
                          href: '/command-window',
                          icon: SquareTerminal,
                      },
                  ]
                : []),
            ...(anywhere.includes('projects.view') ||
            permissions.includes('projects.create')
                ? [
                      {
                          title: t('projects:title'),
                          group: 'work' as const,
                          href: ProjectController.index(),
                          icon: FolderKanban,
                      },
                  ]
                : []),
            ...(anywhere.includes('work.view')
                ? [
                      {
                          title: t('work:title'),
                          group: 'work' as const,
                          href: IssueController.index(),
                          icon: ListTodo,
                      },
                  ]
                : []),
            ...(permissions.includes('servicedesk.view_queues')
                ? [
                      {
                          title: t('servicedesk:module_name'),
                          group: 'work' as const,
                          href: '/service-desk',
                          icon: Headset,
                      },
                  ]
                : []),
            ...(permissions.includes('product.view')
                ? [
                      {
                          title: t('product:title'),
                          group: 'work' as const,
                          href: '/products',
                          icon: Package,
                      },
                  ]
                : []),
            ...(anywhere.includes('planning.view')
                ? [
                      {
                          title: t('planning:capacity.title'),
                          group: 'work' as const,
                          href: '/planning',
                          icon: CalendarRange,
                      },
                  ]
                : []),
            ...(permissions.includes('crm.view')
                ? [
                      {
                          title: t('crm:title'),
                          group: 'work' as const,
                          href: CompanyController.index(),
                          icon: Building2,
                      },
                  ]
                : []),
            ...(permissions.includes('workflow.view')
                ? [
                      {
                          title: t('workflow:title'),
                          group: 'work' as const,
                          href: WorkflowController.index(),
                          icon: Workflow,
                      },
                  ]
                : []),
            ...(anywhere.includes('service_reports.view')
                ? [
                      {
                          title: t('service_reports:title'),
                          group: 'work' as const,
                          href: ReportController.index(),
                          icon: FileText,
                      },
                  ]
                : []),
            ...(anywhere.includes('signoff.request')
                ? [
                      {
                          title: t('signoff:title'),
                          group: 'work' as const,
                          href: '/signoffs',
                          icon: BadgeCheck,
                      },
                  ]
                : []),
            ...(permissions.includes('timesheets.view')
                ? [
                      {
                          title: t('timesheets:title'),
                          group: 'time' as const,
                          href: TimesheetController.index(),
                          icon: Clock,
                      },
                  ]
                : []),
            ...(anywhere.includes('timesheets.approve')
                ? [
                      {
                          title: t('timesheets:approvals.title'),
                          group: 'time' as const,
                          href: ApprovalController.index(),
                          icon: ListChecks,
                      },
                  ]
                : []),
            ...(permissions.includes('timesheets.lock_period')
                ? [
                      {
                          title: t('timesheets:periods.title'),
                          group: 'time' as const,
                          href: PeriodController.index(),
                          icon: CalendarCheck,
                      },
                  ]
                : []),
            ...(permissions.includes('absences.request')
                ? [
                      {
                          title: t('absences:title'),
                          group: 'time' as const,
                          href: AbsenceController.index(),
                          icon: CalendarDays,
                      },
                  ]
                : []),
            ...(permissions.includes('quotes.view')
                ? [
                      {
                          title: t('quotes:title'),
                          group: 'money' as const,
                          href: QuoteController.index(),
                          icon: Handshake,
                      },
                  ]
                : []),
            ...(permissions.includes('invoices.view')
                ? [
                      {
                          title: t('invoices:title'),
                          group: 'money' as const,
                          href: InvoiceController.index(),
                          icon: ReceiptText,
                      },
                  ]
                : []),
            // Of the Business edition (S-2049); each report asks for the rights of its figures.
            ...(anywhere.includes('controlling.view')
                ? [
                      {
                          title: t('controlling:reports.title'),
                          group: 'money' as const,
                          href: '/controlling/reports',
                          icon: Table2,
                      },
                  ]
                : []),
            // Of the Business edition (S-1920); also for who has the rights in one project only.
            ...(['controlling.view', 'invoices.view', 'rates.view_sales'].every(
                (needed) => anywhere.includes(needed),
            )
                ? [
                      {
                          title: t('controlling:revenue.title'),
                          group: 'money' as const,
                          href: '/controlling/revenue',
                          icon: ChartColumn,
                      },
                  ]
                : []),
            ...(permissions.includes('dunning.view')
                ? [
                      {
                          title: t('dunning:title'),
                          group: 'money' as const,
                          href: '/dunning',
                          icon: BellRing,
                      },
                  ]
                : []),
            ...(permissions.includes('einvoice_inbound.view')
                ? [
                      {
                          title: t('einvoice_inbound:title'),
                          group: 'money' as const,
                          href: '/incoming-invoices',
                          icon: Inbox,
                      },
                  ]
                : []),
            ...(permissions.includes('expenses.view')
                ? [
                      {
                          title: t('expenses:title'),
                          group: 'money' as const,
                          href: ExpenseController.index(),
                          icon: Receipt,
                      },
                  ]
                : []),
            ...(permissions.includes('bank.view')
                ? [
                      {
                          title: t('bank:title'),
                          group: 'money' as const,
                          href: '/bank',
                          icon: Landmark,
                      },
                      {
                          title: t('bank:cash.title'),
                          group: 'money' as const,
                          href: '/bank/cash',
                          icon: Wallet,
                      },
                  ]
                : []),
            ...(permissions.includes('rates.manage')
                ? [
                      {
                          title: t('rates:title'),
                          group: 'money' as const,
                          href: RateController.index(),
                          icon: Coins,
                      },
                  ]
                : []),
            // The overview of the work roles (S-1746): the page also asks for the sales rates.
            ...(permissions.includes('rates.manage') &&
            permissions.includes('rates.view_sales')
                ? [
                      {
                          title: t('rates:roles.title'),
                          group: 'money' as const,
                          href: WorkRoleController.index(),
                          icon: BriefcaseBusiness,
                      },
                  ]
                : []),
            ...(permissions.includes('licensing.view')
                ? [
                      {
                          title: t('licensing:title'),
                          group: 'money' as const,
                          href: '/licensing',
                          icon: KeyRound,
                      },
                  ]
                : []),
            ...(anywhere.includes('automation.view')
                ? [
                      {
                          title: t('automation:title'),
                          group: 'automation' as const,
                          href: RuleController.index(),
                          icon: Zap,
                      },
                  ]
                : []),
            ...(permissions.includes('automation_pro.connections.manage')
                ? [
                      {
                          title: t('automation_pro:connections.title'),
                          group: 'automation' as const,
                          href: '/automation/connections',
                          icon: Webhook,
                      },
                  ]
                : []),
            ...(permissions.includes('automation_pro.service_actor.manage')
                ? [
                      {
                          title: t('automation_pro:accounts.title'),
                          group: 'automation' as const,
                          href: '/automation/accounts',
                          icon: Bot,
                      },
                  ]
                : []),
            ...(permissions.includes('ai.settings.manage')
                ? [
                      {
                          title: t('ai:title'),
                          group: 'automation' as const,
                          href: AiController.index(),
                          icon: Sparkles,
                      },
                  ]
                : []),
            ...(permissions.includes('core.users.manage')
                ? [
                      {
                          title: t('core:nav.users'),
                          group: 'admin' as const,
                          href: UserController.index(),
                          icon: Users,
                      },
                  ]
                : []),
            ...(permissions.includes('core.roles.manage')
                ? [
                      {
                          title: t('core:nav.roles'),
                          group: 'admin' as const,
                          href: RoleController.index(),
                          icon: UserCog,
                      },
                  ]
                : []),
            ...(permissions.includes('core.settings.manage')
                ? [
                      {
                          title: t('core:integrations.title'),
                          group: 'admin' as const,
                          href: IntegrationController.index(),
                          icon: Webhook,
                      },
                  ]
                : []),
            ...(permissions.includes('core.settings.manage')
                ? [
                      {
                          title: t('core:nav.external_sharing'),
                          group: 'admin' as const,
                          href: ExternalSharingController.index(),
                          icon: Share2,
                      },
                      {
                          title: t('core:nav.addresses'),
                          group: 'admin' as const,
                          href: AddressController.index(),
                          icon: Globe,
                      },
                      {
                          title: t('core:nav.sign_in_networks'),
                          group: 'admin' as const,
                          href: SignInNetworkController.index(),
                          icon: ShieldCheck,
                      },
                  ]
                : []),
            ...(permissions.includes('core.audit.view')
                ? [
                      {
                          title: t('core:nav.audit'),
                          group: 'admin' as const,
                          href: AuditController.index(),
                          icon: ScrollText,
                      },
                  ]
                : []),
            ...(permissions.includes('core.strings.customize')
                ? [
                      {
                          title: t('core:nav.languages'),
                          group: 'admin' as const,
                          href: LanguageController.index(),
                          icon: Languages,
                      },
                  ]
                : []),
            ...(permissions.includes('core.branding.manage')
                ? [
                      {
                          title: t('core:nav.brand'),
                          group: 'admin' as const,
                          href: BrandController.edit(),
                          icon: Palette,
                      },
                  ]
                : []),
            ...(page.props.licenseAccess
                ? [
                      {
                          title: t('core:nav.license'),
                          group: 'admin' as const,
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
                          group: 'admin' as const,
                          href: DoctorController.index(),
                          icon: Stethoscope,
                      },
                      {
                          title: t('core:nav.updates'),
                          group: 'admin' as const,
                          href: UpdateController.index(),
                          icon: CloudDownload,
                      },
                  ]
                : []),
            ...(permissions.includes('core.modules.manage')
                ? [
                      {
                          title: t('core:nav.modules'),
                          group: 'admin' as const,
                          href: ModuleController.index(),
                          icon: Blocks,
                      },
                  ]
                : []),
            ...(permissions.includes('core.settings.manage')
                ? [
                      {
                          title: t('core:nav.admin_settings'),
                          group: 'admin' as const,
                          href: SettingsController.index(),
                          icon: Settings,
                      },
                  ]
                : []),
        ];

        return items;
    });
}

/** Own pages that are no entries of the menu, offered as actions of the command palette. */
export function useQuickActions(): NavItem[] {
    const permissions = usePage().props.auth.permissions ?? [];

    return [
        // The week grid is where time is booked on a project; the page needs
        // the view permission, the booking itself the book permission.
        ...(permissions.includes('timesheets.view') &&
        permissions.includes('timesheets.book')
            ? [
                  {
                      title: t('core:search.action.book_time'),
                      href: TimesheetController.index(),
                      icon: Clock,
                  },
              ]
            : []),
        {
            title: t('core:search.action.notifications'),
            href: NotificationController.index(),
            icon: Bell,
        },
        {
            title: t('core:search.action.profile'),
            href: profile(),
            icon: UserRound,
        },
        {
            title: t('core:search.action.security'),
            href: security(),
            icon: ShieldCheck,
        },
        {
            title: t('core:search.action.appearance'),
            href: appearance(),
            icon: Palette,
        },
    ];
}
