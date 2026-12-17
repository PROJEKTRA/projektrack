<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { Link, router } from '@inertiajs/vue3';
import { ChevronDown, ChevronUp } from '@lucide/vue';
import { computed, reactive } from 'vue';
import { toast } from 'vue-sonner';
import IssueController from '@/actions/Modules/Work/Http/IssueController';
import { Badge } from '@/components/ui/badge';
import { formatDay } from '@/i18n/formats';
import { t } from '@/i18n/strings';
import { projectOptions } from '../options';
import { choiceName } from '../people';
import type { Named, Options, Row } from '../types';
import InlineCell from './InlineCell.vue';

const props = defineProps<{
    rows: Row[];
    project?: boolean;
    /** Projects whose tasks this person may change in the table. */
    editable?: string[];
    selectable?: boolean;
    /** The headers sort the list; not while a query does. */
    sortable?: boolean;
    sort?: string;
    dir?: string;
    /** Columns the person put away; number and title always show. */
    hidden?: string[];
}>();
const emit = defineEmits<{ sorted: [by: string, dir: string] }>();

/** Sorted by one of these, the list says where each group begins. */
function groupOf(r: Row): string {
    if (props.sort === 'status') {
        return t(`work:filter.${r.category}`);
    }

    if (props.sort === 'priority') {
        return t(`work:priority.${r.priority}`);
    }

    if (props.sort === 'project') {
        return r.project;
    }

    return props.sort === 'assignee'
        ? (r.assignee?.name ?? t('work:filter.nobody'))
        : '';
}

const headed = computed(() =>
    props.rows.map((r, i) => {
        const group = props.sortable ? groupOf(r) : '';
        const before = i > 0 ? groupOf(props.rows[i - 1]) : '';

        return { r, head: group === before ? '' : group };
    }),
);

const SORTS: Record<string, string> = {
    title: 'title',
    project: 'project',
    status: 'status',
    priority: 'priority',
    assignee: 'assignee',
    due_date: 'due',
};
const columns = computed(() =>
    [
        'key',
        'title',
        ...(props.project ? ['project'] : []),
        'status',
        'priority',
        'assignee',
        'due_date',
    ].filter((c) => !props.hidden?.includes(c)),
);
const shows = (column: string) => columns.value.includes(column);
const sortsBy = (column: string) =>
    props.sortable ? SORTS[column] : undefined;
/** What the list is sorted by, "asc" or "desc"; the due date goes without a word too. */
const way = (column: string) =>
    props.sort && SORTS[column] === props.sort
        ? props.dir === 'desc'
            ? 'desc'
            : 'asc'
        : undefined;
const turn = (column: string) =>
    emit('sorted', SORTS[column], way(column) === 'asc' ? 'desc' : 'asc');
const selected = defineModel<string[]>('selected', { default: () => [] });

const options = reactive<Record<string, Options | null>>({});
const all = computed(
    () =>
        props.rows.length > 0 &&
        props.rows.every((r) => selected.value.includes(r.id)),
);

function everything(on: boolean): void {
    selected.value = on ? props.rows.map((r) => r.id) : [];
}

const may = (r: Row) => props.editable?.includes(r.project_id) ?? false;

async function load(r: Row): Promise<void> {
    options[r.project_id] ??= await projectOptions(r.project_id);
}

/** The choices of a project, with what the task has now. */
function choices(r: Row, of: 'people' | 'statuses', now: Named | null) {
    const list = options[r.project_id]?.[of] ?? [];

    return [
        ...(of === 'people' ? [{ value: '', text: t('work:none') }] : []),
        ...(now && !list.some((x) => x.id === now.id)
            ? [{ value: now.id, text: now.name }]
            : []),
        ...list.map((x) => ({ value: x.id, text: choiceName(x) })),
    ];
}

const visit = {
    preserveScroll: true,
    preserveState: true,
    onError: (e: Record<string, string>) =>
        void toast.error(Object.values(e)[0] ?? ''),
};

function change(r: Row, field: string, value: string): void {
    router.patch(
        IssueController.update.url(r.id),
        { [field]: value === '' ? null : value, version: r.version },
        visit,
    );
}

function move(r: Row, status: string): void {
    router.post(IssueController.move.url(r.id), { status }, visit);
}
</script>

<template>
    <div
        class="relative overflow-x-auto rounded-lg border xl:overflow-visible print:overflow-visible"
    >
        <table class="w-full text-sm">
            <thead>
                <tr class="border-b text-muted-foreground">
                    <th
                        v-if="selectable"
                        scope="col"
                        class="p-3 text-start xl:sticky xl:top-0 xl:z-10 xl:bg-card print:hidden"
                    >
                        <input
                            type="checkbox"
                            class="size-4"
                            :checked="all"
                            :aria-label="$t('work:bulk.all')"
                            @change="
                                everything(
                                    ($event.target as HTMLInputElement).checked,
                                )
                            "
                        />
                    </th>
                    <th
                        v-for="column in columns"
                        :key="column"
                        scope="col"
                        class="p-3 text-start font-medium xl:sticky xl:top-0 xl:z-10 xl:bg-card"
                        :aria-sort="
                            way(column) === 'asc'
                                ? 'ascending'
                                : way(column) === 'desc'
                                  ? 'descending'
                                  : undefined
                        "
                    >
                        <button
                            v-if="sortsBy(column)"
                            type="button"
                            class="inline-flex min-h-6 items-center gap-1 font-medium uppercase underline-offset-4 hover:underline"
                            :data-test="`sort-${column}`"
                            @click="turn(column)"
                        >
                            {{ $t(`work:field.${column}`) }}
                            <ChevronUp
                                v-if="way(column) === 'asc'"
                                class="size-3"
                            />
                            <ChevronDown
                                v-else-if="way(column) === 'desc'"
                                class="size-3"
                            />
                        </button>
                        <template v-else>{{
                            $t(`work:field.${column}`)
                        }}</template>
                    </th>
                </tr>
            </thead>
            <tbody>
                <template v-for="{ r, head } in headed" :key="r.id">
                    <tr
                        v-if="head"
                        class="border-b bg-muted/50"
                        data-test="group"
                    >
                        <th
                            scope="colgroup"
                            class="px-3 py-1 text-start font-medium"
                            :colspan="columns.length + (selectable ? 1 : 0)"
                        >
                            <bdi>{{ head }}</bdi>
                        </th>
                    </tr>
                    <tr
                        class="border-b last:border-b-0 focus-within:bg-accent/40"
                        data-test="task-row"
                    >
                        <td v-if="selectable" class="p-3 print:hidden">
                            <input
                                v-model="selected"
                                type="checkbox"
                                class="size-4"
                                :value="r.id"
                                :aria-label="
                                    $t('work:bulk.one', { key: r.key })
                                "
                            />
                        </td>
                        <td class="p-3 whitespace-nowrap text-muted-foreground">
                            <bdi>{{ r.key }}</bdi>
                        </td>
                        <td class="p-3 wrap-anywhere">
                            <Link
                                class="font-medium text-primary underline-offset-4 hover:underline"
                                :href="IssueController.show.url(r.id)"
                                data-task-link
                                :data-peek="r.id"
                                ><bdi>{{ r.title }}</bdi></Link
                            >
                            <span class="mt-1 flex flex-wrap gap-1">
                                <Badge variant="outline"
                                    ><bdi>{{ r.type }}</bdi></Badge
                                >
                                <Badge
                                    v-for="l in r.labels"
                                    :key="l"
                                    variant="secondary"
                                    ><bdi>{{ l }}</bdi></Badge
                                >
                            </span>
                        </td>
                        <td v-if="shows('project')" class="p-3">
                            <bdi>{{ r.project }}</bdi>
                        </td>
                        <template v-if="may(r)">
                            <td v-if="shows('status')" class="p-3">
                                <InlineCell
                                    :label="$t('work:field.status')"
                                    :text="r.status_name"
                                    :value="r.status"
                                    :options="
                                        choices(r, 'statuses', {
                                            id: r.status,
                                            name: r.status_name,
                                        })
                                    "
                                    @open="load(r)"
                                    @save="move(r, $event)"
                                />
                            </td>
                            <td v-if="shows('priority')" class="p-3">
                                <InlineCell
                                    :label="$t('work:field.priority')"
                                    :text="$t(`work:priority.${r.priority}`)"
                                    :value="r.priority"
                                    :options="
                                        [
                                            'highest',
                                            'high',
                                            'normal',
                                            'low',
                                            'lowest',
                                        ].map((p) => ({
                                            value: p,
                                            text: $t(`work:priority.${p}`),
                                        }))
                                    "
                                    @save="change(r, 'priority', $event)"
                                />
                            </td>
                            <td v-if="shows('assignee')" class="p-3">
                                <InlineCell
                                    :label="$t('work:field.assignee')"
                                    :text="r.assignee?.name ?? $t('work:none')"
                                    :value="r.assignee?.id ?? ''"
                                    :options="choices(r, 'people', r.assignee)"
                                    @open="load(r)"
                                    @save="change(r, 'assignee_id', $event)"
                                />
                            </td>
                            <td
                                v-if="shows('due_date')"
                                class="p-3 whitespace-nowrap"
                            >
                                <InlineCell
                                    kind="date"
                                    :label="$t('work:field.due_date')"
                                    :text="
                                        r.due_date
                                            ? formatDay(r.due_date)
                                            : $t('work:none')
                                    "
                                    :value="r.due_date ?? ''"
                                    @save="change(r, 'due_date', $event)"
                                />
                            </td>
                        </template>
                        <template v-else>
                            <td v-if="shows('status')" class="p-3">
                                <bdi>{{ r.status_name }}</bdi>
                            </td>
                            <td v-if="shows('priority')" class="p-3">
                                {{ $t(`work:priority.${r.priority}`) }}
                            </td>
                            <td v-if="shows('assignee')" class="p-3">
                                <bdi>{{ r.assignee?.name }}</bdi>
                            </td>
                            <td
                                v-if="shows('due_date')"
                                class="p-3 whitespace-nowrap"
                            >
                                <bdi v-if="r.due_date">{{
                                    formatDay(r.due_date)
                                }}</bdi>
                            </td>
                        </template>
                    </tr>
                </template>
            </tbody>
        </table>
    </div>
</template>
