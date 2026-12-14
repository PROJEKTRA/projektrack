<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { Head, router } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import BoardController from '@/actions/Modules/Work/Http/BoardController';
import IssueController from '@/actions/Modules/Work/Http/IssueController';
import BarList from '@/components/BarList.vue';
import EmptyState from '@/components/EmptyState.vue';
import Heading from '@/components/Heading.vue';
import SelectField from '@/components/SelectField.vue';
import { formatDay, formatNumber } from '@/i18n/formats';
import { t } from '@/i18n/strings';
import { burndown } from '../board';
import BurndownChart from '../components/BurndownChart.vue';
import FlowCharts from '../components/FlowCharts.vue';
import ProjectTabs from '../components/ProjectTabs.vue';
import type { Dot, Stage } from '../flow';
import type { Day, Project, Sprint, Sum } from '../types';

const props = defineProps<{
    project: Project;
    sprints: Sprint[];
    sprint:
        | (Sprint & { result: { done: Sum; left: Sum } | null; days: Day[] })
        | null;
    velocity: { name: string; planned: Sum; done: Sum }[];
    flow: {
        weeks: { week: string; done: number }[];
        types: {
            name: string;
            done: number;
            lead_days: number;
            cycle_days: number | null;
        }[];
        stages: Stage[];
        points: Dot[];
    };
}>();

defineOptions({
    layout: (page: { project: Project }) => ({
        breadcrumbs: [
            { title: t('work:title'), href: IssueController.index() },
            {
                title: page.project.name,
                href: BoardController.reports(page.project.id),
            },
        ],
    }),
});

// A team that does not use points counts its tasks.
const unit = ref<'points' | 'count'>(
    (props.sprint?.plan?.points ?? 0) > 0 ||
        props.velocity.some((v) => v.done.points > 0)
        ? 'points'
        : 'count',
);
const days = computed(() => {
    const s = props.sprint;

    return s?.start_date && s.end_date
        ? burndown(
              s.days,
              s.start_date,
              s.end_date,
              unit.value,
              s.plan?.[unit.value] ?? 0,
          )
        : [];
});
const worked = computed(() =>
    props.flow.stages.some((s) => s.todo + s.in_progress + s.done > 0),
);
const show = (v: number) => formatNumber(v, Number.isInteger(v) ? 0 : 1);
const average = computed(() =>
    props.velocity.length === 0
        ? 0
        : props.velocity.reduce((sum, v) => sum + v.done[unit.value], 0) /
          props.velocity.length,
);
</script>

<template>
    <Head :title="`${$t('work:tab.reports')}: ${project.name}`" />

    <div class="space-y-6 px-4 py-6">
        <Heading
            :title="project.name"
            :description="$t('work:report.description')"
        />
        <ProjectTabs :project="project" current="reports" />
        <EmptyState
            v-if="!sprint && !worked"
            :title="$t('work:report.none')"
            :description="$t('work:report.none_hint')"
        />
        <template v-if="sprint">
            <div class="grid max-w-xl gap-3 sm:grid-cols-2">
                <SelectField
                    :model-value="sprint.id"
                    name="sprint"
                    :label="$t('work:field.sprint')"
                    :errors="{}"
                    :options="
                        sprints.map((s) => ({ value: s.id, text: s.name }))
                    "
                    @update:model-value="
                        router.get(
                            BoardController.reports.url(project.id),
                            { sprint: $event },
                            { preserveState: true, preserveScroll: true },
                        )
                    "
                />
                <SelectField
                    v-model="unit"
                    name="unit"
                    :label="$t('work:report.unit')"
                    :errors="{}"
                    :options="[
                        { value: 'points', text: $t('work:field.points') },
                        { value: 'count', text: $t('work:title') },
                    ]"
                />
            </div>
            <section class="space-y-3 rounded-xl border bg-card p-4">
                <h2 class="font-medium">{{ $t('work:report.burndown') }}</h2>
                <p v-if="sprint.result" class="text-sm text-muted-foreground">
                    {{
                        $t('work:report.result', {
                            done: show(sprint.result.done[unit]),
                            left: show(sprint.result.left[unit]),
                        })
                    }}
                </p>
                <BurndownChart v-if="days.length > 0" :days="days" />
            </section>
            <section
                v-if="velocity.length > 0"
                class="max-w-3xl space-y-3 rounded-xl border bg-card p-4"
            >
                <h2 class="font-medium">{{ $t('work:report.velocity') }}</h2>
                <p class="text-sm text-muted-foreground">
                    {{ $t('work:report.average', { n: show(average) }) }}
                </p>
                <BarList
                    :title="$t('work:report.done')"
                    :rows="
                        velocity.map((v) => ({
                            label: v.name,
                            value: v.done[unit],
                        }))
                    "
                    :format="show"
                />
                <BarList
                    :title="$t('work:report.planned')"
                    :rows="
                        velocity.map((v) => ({
                            label: v.name,
                            value: v.planned[unit],
                        }))
                    "
                    :format="show"
                />
            </section>
        </template>
        <!-- BL-090: also for work without sprints. -->
        <section
            v-if="worked"
            class="max-w-3xl space-y-4 rounded-xl border bg-card p-4"
            data-test="flow"
        >
            <div>
                <h2 class="font-medium">{{ $t('work:flow.title') }}</h2>
                <p class="text-sm text-muted-foreground">
                    {{ $t('work:flow.hint') }}
                </p>
            </div>
            <div v-if="flow.types.length > 0" class="relative overflow-x-auto">
                <table class="w-full text-sm">
                    <thead class="text-muted-foreground">
                        <tr class="border-b">
                            <th class="py-2 text-start font-medium" scope="col">
                                {{ $t('work:field.issue_type') }}
                            </th>
                            <th class="py-2 text-end font-medium" scope="col">
                                {{ $t('work:report.done') }}
                            </th>
                            <th class="py-2 text-end font-medium" scope="col">
                                {{ $t('work:flow.lead') }}
                            </th>
                            <th class="py-2 text-end font-medium" scope="col">
                                {{ $t('work:flow.cycle') }}
                            </th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr
                            v-for="row in flow.types"
                            :key="row.name"
                            class="border-b last:border-0"
                        >
                            <th class="py-2 text-start font-normal" scope="row">
                                <bdi>{{ row.name }}</bdi>
                            </th>
                            <td class="py-2 text-end tabular-nums">
                                {{ show(row.done) }}
                            </td>
                            <td class="py-2 text-end tabular-nums">
                                {{ show(row.lead_days) }}
                            </td>
                            <td class="py-2 text-end tabular-nums">
                                {{
                                    row.cycle_days === null
                                        ? $t('work:flow.no_start')
                                        : show(row.cycle_days)
                                }}
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <BarList
                v-if="flow.types.length > 0"
                :title="$t('work:flow.weekly')"
                :rows="
                    flow.weeks.map((w) => ({
                        label: formatDay(w.week),
                        value: w.done,
                    }))
                "
                :format="show"
            />
            <FlowCharts :stages="flow.stages" :points="flow.points" />
        </section>
    </div>
</template>
