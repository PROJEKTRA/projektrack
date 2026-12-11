<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { Head, router } from '@inertiajs/vue3';
import { CalendarRange } from '@lucide/vue';
import { computed, reactive, ref } from 'vue';
import { toast } from 'vue-sonner';
import PlanController from '@/actions/Modules/Projects/Http/PlanController';
import ProjectController from '@/actions/Modules/Projects/Http/ProjectController';
import EmptyState from '@/components/EmptyState.vue';
import FormDialog from '@/components/FormDialog.vue';
import GanttChart from '@/components/GanttChart.vue';
import Heading from '@/components/Heading.vue';
import SelectField from '@/components/SelectField.vue';
import TextField from '@/components/TextField.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { t } from '@/i18n/strings';
import type { LinkKind, PlanItem, PlanLink, Zoom } from '@/lib/gantt';
import { narrowed } from '@/lib/gantt';
import DependencyDialog from '../components/DependencyDialog.vue';
import MilestoneDialog from '../components/MilestoneDialog.vue';
import type { MilestoneData } from '../types';

const props = defineProps<{
    project: { id: string; name: string; number: string };
    items: PlanItem[];
    links: PlanLink[];
    /** Milestones and dependencies may be changed. */
    manage: boolean;
    milestones: Record<string, MilestoneData>;
    today: string;
}>();

defineOptions({
    layout: (page: { project: { id: string; name: string } }) => ({
        breadcrumbs: [
            { title: t('projects:title'), href: ProjectController.index() },
            {
                title: page.project.name,
                href: ProjectController.show(page.project.id),
            },
            {
                title: t('projects:plan.title'),
                href: PlanController.show(page.project.id),
            },
        ],
    }),
});

const view = reactive({
    zoom: 'month' as Zoom,
    group: '',
    text: '',
    person: '',
    done: true,
});
const chart = ref<InstanceType<typeof GanttChart> | null>(null);
const people = computed(() =>
    [...new Set(props.items.flatMap((i) => i.people))].sort((a, b) =>
        a.localeCompare(b),
    ),
);

/** What the filters leave, as a tree or by person. */
const shown = computed<PlanItem[]>(() => {
    const text = view.text.trim().toLocaleLowerCase();
    const list = narrowed(
        props.items,
        (i) =>
            (view.done || !i.done) &&
            (view.person === '' || i.people.includes(view.person)) &&
            (text === '' ||
                `${i.code} ${i.name}`.toLocaleLowerCase().includes(text)),
    );

    if (view.group !== 'person') {
        return list;
    }

    const heads = [...people.value, ''];

    return heads.flatMap((name) => {
        const mine = list.filter(
            (i) =>
                !i.summary &&
                (name === '' ? i.people.length === 0 : i.people.includes(name)),
        );
        const days = mine
            .flatMap((i) => [i.from, i.to])
            .filter((d): d is string => d !== null)
            .sort();
        const key = `person:${name}`;

        return mine.length === 0
            ? []
            : [
                  {
                      key,
                      type: 'person',
                      id: key,
                      parent: null,
                      code: '',
                      name: name || t('projects:plan.nobody'),
                      start: days[0] ?? null,
                      end: days.at(-1) ?? null,
                      from: days[0] ?? null,
                      to: days.at(-1) ?? null,
                      summary: true,
                      done: false,
                      people: [],
                      href: null,
                      editable: false,
                  },
                  // Work of two people stands below both of them.
                  ...mine.map((i) => ({
                      ...i,
                      key: `${i.key}@${name}`,
                      parent: key,
                  })),
              ];
    });
});
const named = computed(
    () =>
        new Map(props.items.map((i) => [i.key, `${i.code} ${i.name}`.trim()])),
);

const visit = {
    preserveScroll: true,
    preserveState: true,
    onError: (e: Record<string, string>) =>
        void toast.error(Object.values(e)[0] ?? ''),
};

function plan(item: PlanItem, start: string | null, end: string | null): void {
    router.put(
        PlanController.plan.url([props.project.id, item.type, item.id]),
        { start, end },
        visit,
    );
}

function connect(from: string, to: string, kind: LinkKind): void {
    router.post(
        PlanController.link.url(props.project.id),
        { from, to, kind, lag: 0 },
        visit,
    );
}

function disconnect(link: PlanLink): void {
    router.delete(
        PlanController.unlink.url([props.project.id, link.id]),
        visit,
    );
}

const milestone = ref<PlanItem | null>(null);
const milestoneOpen = ref(false);
const dependency = ref<PlanLink | null>(null);
const dependencyOpen = ref(false);

function editMilestone(item: PlanItem | null): void {
    milestone.value = item;
    milestoneOpen.value = true;
}

function editDependency(link: PlanLink | null): void {
    dependency.value = link;
    dependencyOpen.value = true;
}

const exporting = ref(false);
const sheet = reactive({ format: 'pdf', paper: 'a4', landscape: '1' });

async function download(): Promise<void> {
    exporting.value = false;

    if (sheet.format === 'pdf') {
        window.location.href = PlanController.export.url(props.project.id, {
            query: { paper: sheet.paper, landscape: sheet.landscape },
        });

        return;
    }

    const blob = await chart.value?.png(props.project.name);

    if (!blob) {
        toast.error(t('projects:plan.no_picture'));

        return;
    }

    const link = document.createElement('a');
    link.href = URL.createObjectURL(blob);
    link.download = `${props.project.number}.png`;
    link.click();
    URL.revokeObjectURL(link.href);
}
</script>

<template>
    <Head :title="$t('projects:plan.title')" />

    <div class="space-y-6 px-4 py-6">
        <div class="flex flex-wrap items-start justify-between gap-4">
            <Heading
                :title="$t('projects:plan.title')"
                :description="$t('projects:plan.description')"
            />
            <div class="flex flex-wrap gap-2">
                <template v-if="manage">
                    <Button
                        variant="outline"
                        data-test="new-dependency"
                        @click="editDependency(null)"
                        >{{ $t('projects:plan.dependency') }}</Button
                    >
                    <Button
                        data-test="new-milestone"
                        @click="editMilestone(null)"
                        >{{ $t('projects:plan.milestone') }}</Button
                    >
                </template>
                <Button
                    v-if="items.length > 0"
                    variant="outline"
                    data-test="export"
                    @click="exporting = true"
                    >{{ $t('projects:plan.export') }}</Button
                >
            </div>
        </div>

        <EmptyState
            v-if="items.length === 0"
            :title="$t('projects:plan.empty')"
            :description="$t('projects:plan.empty_hint')"
            :icon="CalendarRange"
        />
        <template v-else>
            <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                <SelectField
                    v-model="view.zoom"
                    name="zoom"
                    :label="$t('projects:plan.zoom')"
                    :errors="{}"
                    :options="
                        ['day', 'week', 'month', 'quarter', 'year'].map(
                            (value) => ({
                                value,
                                text: t(`projects:plan.zoom.${value}`),
                            }),
                        )
                    "
                />
                <SelectField
                    v-model="view.group"
                    name="group"
                    :label="$t('projects:plan.group')"
                    :errors="{}"
                    :options="[
                        { value: '', text: t('projects:plan.group.tree') },
                        {
                            value: 'person',
                            text: t('projects:plan.group.person'),
                        },
                    ]"
                />
                <SelectField
                    v-model="view.person"
                    name="person"
                    :label="$t('projects:plan.person')"
                    :errors="{}"
                    :options="[
                        { value: '', text: t('projects:plan.everybody') },
                        ...people.map((p) => ({ value: p, text: p })),
                    ]"
                />
                <TextField
                    v-model="view.text"
                    name="text"
                    type="search"
                    :label="$t('projects:plan.search')"
                    :errors="{}"
                />
            </div>
            <div class="flex flex-wrap items-center gap-3 text-sm">
                <label class="flex items-center gap-2">
                    <input v-model="view.done" type="checkbox" />
                    {{ $t('projects:plan.with_done') }}
                </label>
                <Button size="sm" variant="ghost" @click="chart?.toToday()">{{
                    $t('projects:plan.today')
                }}</Button>
                <Button size="sm" variant="ghost" @click="chart?.closeAll()">{{
                    $t('projects:plan.close_all')
                }}</Button>
                <Button size="sm" variant="ghost" @click="chart?.openAll()">{{
                    $t('projects:plan.open_all')
                }}</Button>
            </div>
            <GanttChart
                ref="chart"
                :items="shown"
                :links="view.group === '' ? links : []"
                :zoom="view.zoom"
                :today="today"
                :linkable="manage && view.group === ''"
                :label="$t('projects:plan.title')"
                @plan="plan"
                @link="connect"
                @open="editMilestone"
            />
            <p class="text-sm text-muted-foreground">
                {{ $t('projects:plan.keys') }}
            </p>
        </template>

        <section v-if="links.length > 0" class="space-y-3">
            <h2 class="text-lg font-medium">
                {{ $t('projects:plan.dependencies') }}
            </h2>
            <ul class="divide-y rounded-lg border text-sm">
                <li
                    v-for="l in links"
                    :key="l.id"
                    class="flex flex-wrap items-center gap-3 p-3"
                >
                    <span class="grow"
                        ><bdi>{{ named.get(l.from) }}</bdi
                        >,
                        {{
                            $t('projects:plan.then', {
                                kind: $t(
                                    `projects:plan.kind.${l.kind.toLowerCase()}`,
                                ),
                                lag: l.lag,
                            })
                        }}: <bdi>{{ named.get(l.to) }}</bdi></span
                    >
                    <Badge v-if="l.late" variant="destructive">{{
                        $t('projects:plan.late')
                    }}</Badge>
                    <template v-if="manage">
                        <Button
                            size="sm"
                            variant="outline"
                            @click="editDependency(l)"
                            >{{ $t('projects:plan.change') }}</Button
                        >
                        <Button
                            size="sm"
                            variant="outline"
                            @click="disconnect(l)"
                            >{{ $t('projects:plan.delete') }}</Button
                        >
                    </template>
                </li>
            </ul>
        </section>
    </div>

    <MilestoneDialog
        v-model:open="milestoneOpen"
        :project-id="project.id"
        :item="milestone"
        :data="milestone ? (milestones[milestone.id] ?? null) : null"
        :packages="[
            { value: '', text: t('projects:top_level') },
            ...items
                .filter((i) => i.type === 'package')
                .map((i) => ({ value: i.id, text: `${i.code} ${i.name}` })),
        ]"
    />
    <DependencyDialog
        v-model:open="dependencyOpen"
        :project-id="project.id"
        :items="items"
        :link="dependency"
    />
    <FormDialog
        v-model:open="exporting"
        :title="$t('projects:plan.export')"
        :save="$t('projects:plan.download')"
        :processing="false"
        @submit="download"
    >
        <SelectField
            v-model="sheet.format"
            name="format"
            :label="$t('projects:plan.format')"
            :errors="{}"
            :options="[
                { value: 'pdf', text: t('projects:plan.format.pdf') },
                { value: 'png', text: t('projects:plan.format.png') },
            ]"
        />
        <template v-if="sheet.format === 'pdf'">
            <SelectField
                v-model="sheet.paper"
                name="paper"
                :label="$t('projects:plan.paper')"
                :errors="{}"
                :options="
                    ['a4', 'a3', 'letter'].map((value) => ({
                        value,
                        text: t(`projects:plan.paper.${value}`),
                    }))
                "
            />
            <SelectField
                v-model="sheet.landscape"
                name="landscape"
                :label="$t('projects:plan.turn')"
                :errors="{}"
                :options="[
                    { value: '1', text: t('projects:plan.turn.landscape') },
                    { value: '0', text: t('projects:plan.turn.portrait') },
                ]"
            />
        </template>
    </FormDialog>
</template>
