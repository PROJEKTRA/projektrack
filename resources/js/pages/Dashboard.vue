<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import {
    Briefcase,
    CalendarDays,
    CircleCheck,
    Circle,
    CircleMinus,
    Clock,
    FileText,
    Handshake,
    ListChecks,
    Receipt,
    SlidersHorizontal,
    TriangleAlert,
    Wallet,
} from '@lucide/vue';
import { computed, ref } from 'vue';
import GettingStartedController from '@/actions/App/Http/Controllers/GettingStartedController';
import TimesheetController from '@/actions/Modules/Timesheets/Http/TimesheetController';
import DashboardActions from '@/components/DashboardActions.vue';
import DashboardChart from '@/components/DashboardChart.vue';
import DashboardEvents from '@/components/DashboardEvents.vue';
import DashboardResult from '@/components/DashboardResult.vue';
import DashboardTabs from '@/components/DashboardTabs.vue';
import DashboardToday from '@/components/DashboardToday.vue';
import { Button } from '@/components/ui/button';
import { t } from '@/i18n/strings';
import type { Chart, PeriodResult } from '@/lib/chart';
import { settledCount } from '@/lib/steps';
import type { Step } from '@/lib/steps';
import { dashboard, setup } from '@/routes';

const props = defineProps<{
    actions: { label: string; href: string; icon: string }[];
    cards: {
        label: string;
        name?: string;
        value: string;
        /** A second figure under the number, for example the amount. */
        detail?: string;
        href: string;
        alert?: boolean;
    }[];
    charts: Chart[];
    /** Null for who may not see the figures. */
    result?: PeriodResult | null;
    steps: Step[];
    tasks: InstanceType<typeof DashboardToday>['$props']['tasks'];
    news: InstanceType<typeof DashboardToday>['$props']['news'];
    events: InstanceType<typeof DashboardEvents>['$props']['events'];
    /** Dashboards of the person beside this page (S-2048); null without them. */
    boards?: {
        boards: { name: string; href: string }[];
        shared: string | null;
        arrange: string | null;
    } | null;
}>();

// The week page is offered where the person has the hours card, that is: the module is on and may be used.
const mayBook = computed(() =>
    props.cards.some((card) => card.href.includes('/timesheets')),
);

// The area a card leads to gives it its picture and colour.
const LOOKS = [
    ['/absences', CalendarDays, 'bg-info-subtle text-info'],
    ['/expenses', Wallet, 'bg-warning-subtle text-warning'],
    ['/projects', Briefcase, 'bg-accent text-accent-foreground'],
    ['/tasks', ListChecks, 'bg-success-subtle text-success'],
    ['/time', Clock, 'bg-info-subtle text-info'],
    ['/invoices', Receipt, 'bg-success-subtle text-success'],
    ['/quotes', Handshake, 'bg-warning-subtle text-warning'],
] as const;

function look(card: { href: string; alert?: boolean }) {
    const found = LOOKS.find(([area]) => card.href.includes(area));

    return card.alert
        ? { icon: TriangleAlert, tone: 'bg-danger-subtle text-danger' }
        : {
              icon: found?.[1] ?? FileText,
              tone: found?.[2] ?? 'bg-muted text-muted-foreground',
          };
}

// Skipping is for the whole tenant (S-0936), unlike hiding the list.
const busy = ref(false);

function setSkipped(step: Step, skipped: boolean): void {
    const action = skipped
        ? GettingStartedController.skip
        : GettingStartedController.undo;

    router.post(
        action.url(),
        { step: step.label },
        {
            preserveScroll: true,
            onStart: () => (busy.value = true),
            onFinish: () => (busy.value = false),
        },
    );
}

// Done steps fold away; the list shows what is left.
const showDone = ref(false);

// Only a convenience of this browser: the list is hidden, not finished.
const KEY = 'getting-started-hidden';
const hidden = ref(false);

try {
    hidden.value = localStorage.getItem(KEY) === '1';
} catch {
    // Storage is blocked: the list just stays visible.
}

function setHidden(value: boolean): void {
    hidden.value = value;

    try {
        localStorage.setItem(KEY, value ? '1' : '0');
    } catch {
        // See above.
    }
}

defineOptions({
    layout: () => ({
        breadcrumbs: [
            {
                title: t('core:nav.dashboard'),
                href: dashboard(),
            },
        ],
    }),
});
</script>

<template>
    <Head :title="$t('core:nav.dashboard')" />

    <div class="space-y-6 px-4 py-6">
        <div class="flex flex-wrap items-start justify-between gap-4">
            <h1 class="text-3xl font-normal tracking-tight">
                {{ $t('core:nav.dashboard') }}
            </h1>
            <div class="flex flex-wrap gap-2">
                <Button
                    v-if="boards?.arrange"
                    as-child
                    variant="outline"
                    data-test="arrange"
                >
                    <Link :href="boards.arrange"
                        ><SlidersHorizontal aria-hidden="true" />{{
                            $t('core:dashboard.arrange')
                        }}</Link
                    >
                </Button>
                <Button v-if="mayBook" as-child data-test="book-time">
                    <Link :href="TimesheetController.index()"
                        ><Clock aria-hidden="true" />{{
                            $t('core:dashboard.book_time')
                        }}</Link
                    >
                </Button>
            </div>
        </div>

        <DashboardTabs
            v-if="boards && (boards.boards.length || boards.shared)"
            :boards="boards"
        />

        <DashboardActions :actions="actions" />

        <section
            v-if="steps.length && !hidden"
            class="rounded-card border bg-card p-5"
            data-test="steps"
        >
            <div class="flex flex-wrap items-center gap-x-3 gap-y-2">
                <Link
                    :href="setup()"
                    class="order-last inline-flex min-h-6 items-center text-sm underline underline-offset-4 pointer-coarse:min-h-10"
                    data-test="setup-guide"
                    >{{ $t('core:setup.title') }}</Link
                >
                <h2 class="font-medium">{{ $t('core:dashboard.steps') }}</h2>
                <span class="me-auto text-sm text-muted-foreground">{{
                    $t('core:dashboard.steps_done', {
                        done: settledCount(steps),
                        all: steps.length,
                    })
                }}</span>
                <Button
                    size="sm"
                    variant="ghost"
                    class="text-muted-foreground"
                    @click="setHidden(true)"
                    >{{ $t('core:dashboard.hide') }}</Button
                >
            </div>
            <div
                class="mt-3 h-1.5 overflow-hidden rounded-full bg-muted"
                aria-hidden="true"
            >
                <div
                    class="h-full rounded-full bg-signal"
                    :style="{
                        inlineSize: `${(settledCount(steps) / steps.length) * 100}%`,
                    }"
                ></div>
            </div>
            <ol class="mt-3 grid gap-x-6 gap-y-1 md:grid-cols-2">
                <li
                    v-for="step in showDone
                        ? steps
                        : steps.filter((step) => !step.done)"
                    :key="step.label"
                    class="flex items-center gap-2"
                    :data-test="`step-${step.label}`"
                >
                    <Link
                        :href="step.href"
                        class="flex grow items-center gap-2 rounded-md p-1 text-sm hover:bg-accent"
                    >
                        <component
                            :is="
                                step.done
                                    ? CircleCheck
                                    : step.skipped
                                      ? CircleMinus
                                      : Circle
                            "
                            class="size-4 shrink-0"
                            :class="
                                step.done
                                    ? 'text-primary'
                                    : 'text-muted-foreground'
                            "
                        />
                        <span
                            :class="
                                step.done || step.skipped
                                    ? 'text-muted-foreground'
                                    : ''
                            "
                            >{{ $t(step.label) }}</span
                        >
                        <span
                            v-if="step.skipped && !step.done"
                            class="text-xs text-muted-foreground"
                            >{{ $t('core:dashboard.skipped') }}</span
                        >
                        <span
                            v-if="step.done || !step.skipped"
                            class="sr-only"
                            >{{
                                step.done
                                    ? $t('core:dashboard.done')
                                    : $t('core:dashboard.open')
                            }}</span
                        >
                    </Link>
                    <Button
                        v-if="!step.done"
                        size="sm"
                        variant="ghost"
                        class="text-muted-foreground"
                        :disabled="busy"
                        :aria-label="
                            step.skipped
                                ? $t('core:dashboard.undo_skip_step', {
                                      step: $t(step.label),
                                  })
                                : $t('core:dashboard.skip_step', {
                                      step: $t(step.label),
                                  })
                        "
                        @click="setSkipped(step, !step.skipped)"
                        >{{
                            step.skipped
                                ? $t('core:dashboard.undo_skip')
                                : $t('core:dashboard.skip')
                        }}</Button
                    >
                </li>
            </ol>
            <Button
                v-if="steps.some((step) => step.done)"
                size="sm"
                variant="ghost"
                class="mt-2 text-muted-foreground"
                :aria-expanded="showDone"
                data-test="steps-done-toggle"
                @click="showDone = !showDone"
                >{{
                    $t('core:dashboard.steps_completed', {
                        count: steps.filter((step) => step.done).length,
                    })
                }}</Button
            >
        </section>
        <Button
            v-else-if="steps.length"
            size="sm"
            variant="ghost"
            @click="setHidden(false)"
            >{{ $t('core:dashboard.show') }}</Button
        >
        <DashboardToday :tasks="tasks" :news="news" />
        <DashboardEvents v-if="events.length" :events="events" />
        <p v-if="cards.length === 0" class="text-muted-foreground">
            {{ $t('core:dashboard.empty') }}
        </p>
        <ul v-else class="grid grid-cols-2 gap-3 lg:grid-cols-3">
            <li v-for="card in cards" :key="card.label + (card.name ?? '')">
                <Link
                    :href="card.href"
                    class="flex h-full items-start gap-4 rounded-card border bg-card p-4 transition hover:-translate-y-0.5 focus-visible:ring-[3px] focus-visible:ring-ring focus-visible:outline-hidden"
                >
                    <span
                        class="hidden size-11 shrink-0 place-items-center rounded-input xl:grid"
                        :class="look(card).tone"
                        aria-hidden="true"
                    >
                        <component :is="look(card).icon" class="size-5" />
                    </span>
                    <span class="min-w-0">
                        <span
                            class="block text-2xl font-semibold tabular-nums"
                            :class="card.alert ? 'text-destructive' : ''"
                            ><TriangleAlert
                                v-if="card.alert"
                                class="me-1.5 inline size-5 align-baseline xl:hidden"
                                aria-hidden="true"
                            /><bdi>{{ card.value }}</bdi></span
                        >
                        <span
                            v-if="card.detail"
                            class="block font-medium tabular-nums"
                            data-test="card-detail"
                            ><bdi>{{ card.detail }}</bdi></span
                        >
                        <span class="block text-sm text-muted-foreground"
                            ><bdi>{{ card.name ?? $t(card.label) }}</bdi></span
                        >
                    </span>
                </Link>
            </li>
        </ul>
        <!-- With the charts, below what needs action. -->
        <DashboardResult v-if="result" :result="result" />
        <div v-if="charts.length" class="grid gap-4 lg:grid-cols-2">
            <DashboardChart v-for="c in charts" :key="c.key" :chart="c" />
        </div>
    </div>
</template>
