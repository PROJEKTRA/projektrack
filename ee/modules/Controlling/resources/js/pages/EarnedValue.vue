<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    Proprietary. Not part of the Community Edition.
-->
<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { computed } from 'vue';
import EarnedValueController from '@/actions/Modules/Controlling/Http/EarnedValueController';
import ProjectController from '@/actions/Modules/Projects/Http/ProjectController';
import Heading from '@/components/Heading.vue';
import { Button } from '@/components/ui/button';
import { formatDay, formatMoney, formatNumber } from '@/i18n/formats';
import { t } from '@/i18n/strings';
import { formatHours } from '@/lib/hours';

/** S-1918: what the work done is worth in the plan, and what the project will take in the end. */
type Cost = {
    currency: string;
    planned_minor: number;
    planned_value_minor: number | null;
    earned_minor: number;
    actual_minor: number | null;
    outside_minor: number;
    without_cost: number;
    expenses_other: number;
    cost_index: number | null;
    time_index: number | null;
    at_completion_minor: number | null;
    difference_minor: number | null;
};

const props = defineProps<{
    project: { id: string; number: string; name: string };
    forecast: {
        day: string;
        percent_complete: number;
        hours: {
            planned_minutes: number;
            earned_minutes: number;
            approved_minutes: number;
            outside_minutes: number;
            at_completion_minutes: number | null;
            difference_minutes: number | null;
        };
        without_planned_hours: string[];
        cost?: Cost;
        without_planned_cost?: string[];
        without_days?: string[];
    };
}>();

defineOptions({
    layout: (page: {
        project: { id: string; number: string; name: string };
    }) => ({
        breadcrumbs: [
            { title: t('projects:title'), href: ProjectController.index() },
            {
                title: `${page.project.number} ${page.project.name}`,
                href: ProjectController.show(page.project.id),
            },
            {
                title: t('controlling:earned.title'),
                href: EarnedValueController.index(page.project.id),
            },
        ],
    }),
});

type Line = { key: string; value: string };

const unknown = () => t('controlling:earned.not_known');
const hours = (minutes: number | null) =>
    minutes === null ? unknown() : formatHours(minutes);
const index = (value: number | null) =>
    value === null ? unknown() : formatNumber(value / 100, 2);

/** "1,528.89 more than planned": the direction in words, not in a colour. */
function difference(value: number | null, text: (n: number) => string): string {
    if (value === null) {
        return unknown();
    }

    return value === 0
        ? t('controlling:earned.as_planned')
        : t(`controlling:earned.${value > 0 ? 'more' : 'less'}`, {
              amount: text(Math.abs(value)),
          });
}

const inHours = computed<Line[]>(() => {
    const h = props.forecast.hours;

    return [
        { key: 'planned_hours', value: hours(h.planned_minutes) },
        { key: 'earned_hours', value: hours(h.earned_minutes) },
        { key: 'approved_hours', value: hours(h.approved_minutes) },
        { key: 'hours_at_completion', value: hours(h.at_completion_minutes) },
        {
            key: 'difference',
            value: difference(h.difference_minutes, formatHours),
        },
        ...(h.outside_minutes
            ? [{ key: 'outside_hours', value: hours(h.outside_minutes) }]
            : []),
    ];
});

const inMoney = computed<Line[]>(() => {
    const c = props.forecast.cost;

    if (!c) {
        return [];
    }

    const money = (minor: number | null) =>
        minor === null ? unknown() : formatMoney(minor, c.currency);

    return [
        { key: 'planned_cost', value: money(c.planned_minor) },
        { key: 'planned_value', value: money(c.planned_value_minor) },
        { key: 'earned_value', value: money(c.earned_minor) },
        { key: 'cost_so_far', value: money(c.actual_minor) },
        { key: 'cost_index', value: index(c.cost_index) },
        { key: 'time_index', value: index(c.time_index) },
        { key: 'cost_at_completion', value: money(c.at_completion_minor) },
        {
            key: 'difference',
            value: difference(c.difference_minor, (n) =>
                formatMoney(n, c.currency),
            ),
        },
        ...(c.outside_minor
            ? [{ key: 'outside_cost', value: money(c.outside_minor) }]
            : []),
    ];
});

/** What has to be entered so that a figure becomes known. */
const hints = computed<string[]>(() => {
    const f = props.forecast;
    const names = (key: string, list?: string[]) =>
        list?.length
            ? [
                  t(`controlling:earned.${key}`, {
                      count: list.length,
                      names: list.join(', '),
                  }),
              ]
            : [];

    return [
        ...(f.hours.earned_minutes === 0 && f.percent_complete === 0
            ? [t('controlling:earned.enter_percent')]
            : []),
        ...names('without_planned_hours', f.without_planned_hours),
        ...names('without_planned_cost', f.without_planned_cost),
        ...names('without_days', f.without_days),
        ...(f.cost?.without_cost
            ? [
                  t('controlling:earned.without_cost', {
                      count: f.cost.without_cost,
                  }),
              ]
            : []),
        ...(f.cost?.expenses_other
            ? [
                  t('controlling:earned.expenses_other', {
                      count: f.cost.expenses_other,
                  }),
              ]
            : []),
    ];
});
</script>

<template>
    <Head :title="$t('controlling:earned.title')" />

    <div class="space-y-6 px-4 py-6">
        <Heading
            :title="$t('controlling:earned.title')"
            :description="$t('controlling:earned.description')"
            about="earned"
        />
        <p class="text-sm">
            <bdi>{{ project.number }}</bdi> <bdi>{{ project.name }}</bdi>,
            <bdi>{{ formatDay(forecast.day) }}</bdi>
        </p>
        <div class="grid gap-4 md:grid-cols-2">
            <section
                v-for="part in [
                    { key: 'in_hours', lines: inHours },
                    { key: 'in_money', lines: inMoney },
                ].filter((p) => p.lines.length > 0)"
                :key="part.key"
                class="space-y-2 rounded-lg border p-4"
                :data-test="part.key"
            >
                <h2 class="font-medium">
                    {{ $t(`controlling:earned.${part.key}`) }}
                </h2>
                <dl class="space-y-1 text-sm">
                    <div
                        v-for="line in part.lines"
                        :key="line.key"
                        class="flex flex-wrap justify-between gap-x-3"
                        :data-test="`earned-${line.key}`"
                    >
                        <dt class="text-muted-foreground">
                            {{ $t(`controlling:earned.${line.key}`) }}
                        </dt>
                        <dd class="font-medium tabular-nums">
                            <bdi>{{ line.value }}</bdi>
                        </dd>
                    </div>
                </dl>
            </section>
        </div>
        <ul
            v-if="hints.length"
            class="list-disc space-y-1 ps-5 text-sm"
            data-test="hints"
        >
            <li v-for="hint in hints" :key="hint">{{ hint }}</li>
        </ul>
        <p class="max-w-3xl text-sm text-muted-foreground">
            {{ $t('controlling:earned.how') }}
        </p>
        <Button as-child variant="outline" size="sm"
            ><Link :href="ProjectController.show(project.id)">{{
                $t('controlling:earned.back')
            }}</Link></Button
        >
    </div>
</template>
