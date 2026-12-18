<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import AiController from '@/actions/Modules/Ai/Http/AiController';
import RuleController from '@/actions/Modules/Automation/Http/RuleController';
import { Link, router, usePage } from '@inertiajs/vue3';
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
    Share2,
    Sparkles,
    Stethoscope,
    Users,
    Webhook,
    Workflow,
    Zap,
} from '@lucide/vue';
import { computed, onUnmounted } from 'vue';
import IntegrationController from '@/actions/App/Http/Controllers/Admin/IntegrationController';
import LanguageController from '@/actions/App/Http/Controllers/Admin/LanguageController';
import AuditController from '@/actions/App/Http/Controllers/Admin/AuditController';
import BrandController from '@/actions/App/Http/Controllers/Admin/BrandController';
import DoctorController from '@/actions/App/Http/Controllers/Admin/DoctorController';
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
import QuoteController from '@/actions/Modules/Quotes/Http/QuoteController';
import InvoiceController from '@/actions/Modules/Invoices/Http/InvoiceController';
import ReportController from '@/actions/Modules/ServiceReports/Http/ReportController';
import IssueController from '@/actions/Modules/Work/Http/IssueController';
import WorkflowController from '@/actions/Modules/Workflow/Http/WorkflowController';
import UserController from '@/actions/App/Http/Controllers/Admin/UserController';
import AppLogo from '@/components/AppLogo.vue';
import NavMain from '@/components/NavMain.vue';
import NavUser from '@/components/NavUser.vue';
import {
    Sidebar,
    SidebarContent,
    SidebarFooter,
    SidebarHeader,
    SidebarMenu,
    SidebarMenuButton,
    SidebarMenuItem,
    useSidebar,
} from '@/components/ui/sidebar';
import { t } from '@/i18n/strings';
import { dashboard } from '@/routes';
import type { NavItem } from '@/types';

const page = usePage();

// On a phone the menu is a sheet over the page: a page that was chosen closes it.
const { setOpenMobile } = useSidebar();
onUnmounted(router.on('navigate', () => setOpenMobile(false)));

// Entries the user may open; the server checks every action again.
const mainNavItems = computed<NavItem[]>(() => {
    const permissions = page.props.auth.permissions ?? [];
    const anywhere = page.props.auth.permissionsAnywhere ?? [];

    const items: NavItem[] = [
        {
            title: t('core:nav.dashboard'),
            href: dashboard(),
            icon: LayoutGrid,
        },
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
</script>

<template>
    <Sidebar collapsible="icon" variant="inset">
        <SidebarHeader>
            <SidebarMenu>
                <SidebarMenuItem>
                    <SidebarMenuButton size="lg" as-child>
                        <Link :href="dashboard()">
                            <AppLogo />
                        </Link>
                    </SidebarMenuButton>
                </SidebarMenuItem>
            </SidebarMenu>
        </SidebarHeader>

        <SidebarContent>
            <NavMain :items="mainNavItems" />
        </SidebarContent>

        <SidebarFooter>
            <NavUser />
        </SidebarFooter>
    </Sidebar>
    <slot />
</template>
