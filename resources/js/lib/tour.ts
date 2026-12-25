/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

import { router } from '@inertiajs/vue3';
import { computed, ref } from 'vue';

/*
 * Guided tours through the real pages (PRD-HELP-02): own code, nothing is
 * loaded from elsewhere and nothing is recorded. A step points at an element
 * of a page; a step whose element is not there for this person is left out.
 */

export type Step = { page: string; href: string; target: string; text: string };
export type Tour = { key: string; title: string; steps: Step[] };

const step = (
    page: string,
    href: string,
    target: string,
    text: string,
): Step => ({ page, href, target: `[data-test${target}]`, text });

const DAY = ['Timesheets::Day', '/timesheets/day'] as const;
const REPORTS = ['ServiceReports::Reports', '/service-reports'] as const;
const PROJECTS = ['Projects::Projects', '/projects'] as const;
const TASKS = ['Work::Tasks', '/tasks'] as const;
const WORKFLOWS = ['Workflow::Workflows', '/workflows'] as const;
const RULES = ['Automation::Rules', '/automation'] as const;

export const TOURS: Tour[] = [
    {
        key: 'time',
        title: 'core:tour.time.title',
        steps: [
            step(...DAY, '="pick-day"', 'core:tour.time.day'),
            step(...DAY, '^="hours-"', 'core:tour.time.hours'),
            step(...DAY, '^="note-"', 'core:tour.time.note'),
            step(...DAY, '="timer-start"', 'core:tour.time.timer'),
            step(
                'Timesheets::Week',
                '/timesheets',
                '="submit-week"',
                'core:tour.time.submit',
            ),
        ],
    },
    {
        key: 'report',
        title: 'core:tour.report.title',
        steps: [
            step(...REPORTS, '="new-report"', 'core:tour.report.new'),
            step(...REPORTS, '="batch"', 'core:tour.report.batch'),
            step(...REPORTS, '="approve-report"', 'core:tour.report.approve'),
            step(...REPORTS, '="create-invoice"', 'core:tour.report.invoice'),
        ],
    },
    {
        key: 'project',
        title: 'core:tour.project.title',
        steps: [
            step(...PROJECTS, '="new-project"', 'core:tour.project.new'),
            step(...PROJECTS, '="templates"', 'core:tour.project.template'),
        ],
    },
    {
        key: 'tasks',
        title: 'core:tour.tasks.title',
        steps: [
            step(...TASKS, '="new-task"', 'core:tour.tasks.new'),
            step(...TASKS, '^="view-"', 'core:tour.tasks.views'),
            step(...TASKS, '="task-filters"', 'core:tour.tasks.filters'),
            step(...TASKS, '="task-row"', 'core:tour.tasks.open'),
        ],
    },
    {
        key: 'workflow',
        title: 'core:tour.workflow.title',
        steps: [
            step(...WORKFLOWS, '="new-workflow"', 'core:tour.workflow.new'),
            step(...WORKFLOWS, '^="workflow-open-"', 'core:tour.workflow.open'),
        ],
    },
    {
        key: 'rule',
        title: 'core:tour.rule.title',
        steps: [
            step(...RULES, '="new-rule"', 'core:tour.rule.new'),
            step(...RULES, '="turn-rule"', 'core:tour.rule.turn'),
        ],
    },
];

const tour = ref<Tour | null>(null);
const at = ref(0);

export const currentStep = computed(() => tour.value?.steps[at.value] ?? null);
export const progress = computed(() => ({
    title: tour.value?.title ?? '',
    step: at.value + 1,
    all: tour.value?.steps.length ?? 0,
}));

/** The tours that begin on a page. */
export function toursOf(page: string): Tour[] {
    return TOURS.filter((t) => t.steps.some((s) => s.page === page));
}

export function endTour(): void {
    tour.value = null;
    at.value = 0;
}

/** Go by this many steps; past either end the tour is over. */
export function goTour(by: number): void {
    at.value += by;
    const next = currentStep.value;

    if (!next || at.value < 0) {
        endTour();
    } else if (location.pathname !== next.href) {
        router.visit(next.href);
    }
}

export function startTour(which: Tour): void {
    tour.value = which;
    at.value = 0;
    goTour(0);
}
