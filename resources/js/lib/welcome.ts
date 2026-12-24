/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { ref } from 'vue';
import NotificationController from '@/actions/App/Http/Controllers/NotificationController';
import SetupController from '@/actions/App/Http/Controllers/SetupController';
import TourController from '@/actions/App/Http/Controllers/TourController';
import UserController from '@/actions/App/Http/Controllers/Admin/UserController';
import AbsenceController from '@/actions/Modules/Absences/Http/AbsenceController';
import InvoiceController from '@/actions/Modules/Invoices/Http/InvoiceController';
import ProjectController from '@/actions/Modules/Projects/Http/ProjectController';
import QuoteController from '@/actions/Modules/Quotes/Http/QuoteController';
import ApprovalController from '@/actions/Modules/Timesheets/Http/ApprovalController';
import TimesheetController from '@/actions/Modules/Timesheets/Http/TimesheetController';
import IssueController from '@/actions/Modules/Work/Http/IssueController';
import { requestJson } from '@/lib/requestJson';
import { endTour } from '@/lib/tour';
import { dashboard } from '@/routes';

/*
 * The short product tour (S-1714): four to six cards about the places a person
 * may use. It never navigates and never blocks the page. The server only
 * remembers that it was finished or skipped.
 */

export type WelcomeStep = { title: string; text: string; href?: string };

const step = (key: string, href?: string): WelcomeStep => ({
    title: `core:tour.welcome.${key}.title`,
    text: `core:tour.welcome.${key}.text`,
    href,
});

/**
 * The steps for what the person may do. The permissions hold only those of
 * enabled modules, so a switched-off module has no step.
 */
export function welcomeSteps(
    permissions: string[],
    anywhere: string[],
): WelcomeStep[] {
    const may = (key: string) => permissions.includes(key);
    const quotes = may('quotes.view');
    const invoices = may('invoices.view');
    // In the order of what a person looks for first.
    const own = [
        may('timesheets.view') &&
            may('timesheets.book') &&
            step('time', TimesheetController.day.url()),
        anywhere.includes('work.view') &&
            step('tasks', IssueController.index.url()),
        anywhere.includes('timesheets.approve') &&
            step('approvals', ApprovalController.index.url()),
        invoices
            ? step(quotes ? 'sales' : 'invoices', InvoiceController.index.url())
            : quotes && step('quotes', QuoteController.index.url()),
        may('core.settings.manage')
            ? step('setup', SetupController.url())
            : may('core.users.manage') &&
              step('people', UserController.index.url()),
        (anywhere.includes('projects.view') || may('projects.create')) &&
            step('projects', ProjectController.index.url()),
        may('absences.request') &&
            step('absences', AbsenceController.index.url()),
    ]
        .filter((s): s is WelcomeStep => !!s)
        .slice(0, 5);

    // Room is left: begin with the overview. Little to show: what everybody has.
    const steps =
        own.length < 5 ? [step('overview', dashboard.url()), ...own] : [...own];
    const everybody = [
        step('search'),
        step('notifications', NotificationController.index.url()),
    ];

    while (steps.length < 3) {
        steps.push(everybody.shift()!);
    }

    return [...steps, step('help')];
}

/** The open tour: whose it is and at which step. */
export const welcome = ref<{ user: string; at: number } | null>(null);
/* Closed in this window: the page may still hold the person as it was before. */
const closed = new Set<string>();

/** Asked for in the help, or the first time. */
export function startWelcome(user: string): void {
    endTour();
    welcome.value = { user, at: 0 };
}

/** By itself only for a person the server says never saw it. */
export function offerWelcome(user: {
    id: string;
    tour_seen_at: string | null;
}): void {
    if (
        user.tour_seen_at === null &&
        !closed.has(user.id) &&
        welcome.value?.user !== user.id
    ) {
        welcome.value = { user: user.id, at: 0 };
    }
}

/** Finished or skipped: it does not start by itself again. */
export function closeWelcome(): void {
    if (!welcome.value) {
        return;
    }

    closed.add(welcome.value.user);
    welcome.value = null;
    void requestJson('POST', TourController.url(), {});
}
