<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { ListTodo } from '@lucide/vue';
import { computed, reactive, ref, watch } from 'vue';
import FieldController from '@/actions/Modules/Work/Http/FieldController';
import IssueController from '@/actions/Modules/Work/Http/IssueController';
import SearchController from '@/actions/Modules/Work/Http/SearchController';
import SettingsController from '@/actions/Modules/Work/Http/SettingsController';
import EmptyState from '@/components/EmptyState.vue';
import Heading from '@/components/Heading.vue';
import SelectField from '@/components/SelectField.vue';
import TextField from '@/components/TextField.vue';
import { Button } from '@/components/ui/button';
import { t } from '@/i18n/strings';
import BulkDialog from '../components/BulkDialog.vue';
import FilterBar from '../components/FilterBar.vue';
import PqlInput from '../components/PqlInput.vue';
import ProjectTabs from '../components/ProjectTabs.vue';
import ShortcutHelp from '../components/ShortcutHelp.vue';
import TaskDialog from '../components/TaskDialog.vue';
import TaskTable from '../components/TaskTable.vue';
import { useShortcuts } from '../shortcuts';
import type { Kept, Named, Options, Project, Row } from '../types';

const props = defineProps<{
    projects: Named[];
    project: Project | null;
    creatable: string[];
    editable: string[];
    bulk: boolean;
    kept: Kept[];
    pqlError: string | null;
    filters: Record<string, string>;
    issues: Row[];
    page: number;
    pages: number;
    total: number;
    options: Options | null;
}>();

defineOptions({
    layout: () => ({
        breadcrumbs: [
            { title: t('work:title'), href: IssueController.index() },
        ],
    }),
});

const rights = computed(() => usePage().props.auth.permissions ?? []);
const filter = reactive({
    q: props.filters.q ?? '',
    project: props.filters.project ?? '',
    state: props.filters.state ?? '',
    assignee: props.filters.assignee ?? '',
    type: props.filters.type ?? '',
    label: props.filters.label ?? '',
    sprint: props.filters.sprint ?? '',
    priority: props.filters.priority ?? '',
    sort: props.filters.sort ?? '',
});
const creating = ref(false);
const creatable = computed(() =>
    props.projects.filter((p) => props.creatable.includes(p.id)),
);

// Either the fields or the query language narrows the list.
const language = ref((props.filters.pql ?? '') !== '');
const pql = ref(props.filters.pql ?? '');
const selected = ref<string[]>([]);
const changing = ref(false);
const help = ref(false);

// Only what is on the page can be chosen.
watch(
    () => props.issues,
    (rows) =>
        (selected.value = selected.value.filter((id) =>
            rows.some((r) => r.id === id),
        )),
);
const oneProject = computed(() => {
    const ids = new Set(
        props.issues
            .filter((r) => selected.value.includes(r.id))
            .map((r) => r.project_id),
    );

    return props.project !== null && ids.size === 1;
});

function query(page = 1): Record<string, string> {
    const given = Object.entries(
        language.value ? { pql: pql.value.trim() } : filter,
    ).filter(([, v]) => v !== '');

    return {
        ...Object.fromEntries(given),
        ...(page > 1 ? { page: String(page) } : {}),
    };
}

function search(): void {
    router.get(IssueController.index.url(), query(), {
        preserveState: true,
        preserveScroll: true,
    });
}

/** Types, labels and sprints belong to the project that was chosen before. */
function otherProject(): void {
    Object.assign(filter, { type: '', label: '', sprint: '' });

    if (!['', 'me', 'none'].includes(filter.assignee)) {
        filter.assignee = '';
    }

    search();
}

function change(to: boolean): void {
    language.value = to;

    if (!to && (props.filters.pql ?? '') !== '') {
        search();
    }
}

function openKept(text: string): void {
    pql.value = text;
    language.value = true;
    search();
}

function links(): HTMLElement[] {
    return [...document.querySelectorAll<HTMLElement>('[data-task-link]')];
}

/** The next or the one before, from wherever the focus is. */
function walk(step: number): void {
    const list = links();
    const row = document.activeElement?.closest('tr');
    const at = list.findIndex((l) => row?.contains(l));
    list[
        at < 0
            ? step > 0
                ? 0
                : list.length - 1
            : Math.min(Math.max(at + step, 0), list.length - 1)
    ]?.focus();
}

function choose(): void {
    const row = document.activeElement?.closest('tr');
    const id = props.issues[links().findIndex((l) => row?.contains(l))]?.id;

    if (props.bulk && id) {
        selected.value = selected.value.includes(id)
            ? selected.value.filter((x) => x !== id)
            : [...selected.value, id];
    }
}

useShortcuts({
    '/': () =>
        document.querySelector<HTMLElement>('form[role=search] input')?.focus(),
    c: () => (creating.value = creatable.value.length > 0),
    j: () => walk(1),
    k: () => walk(-1),
    x: choose,
    '?': () => (help.value = true),
});

const any = (list: { value: string; text: string }[]) => [
    { value: '', text: t('work:filter.any') },
    ...list,
];
const named = (list: Named[]) =>
    list.map((x) => ({ value: x.id, text: x.name }));
</script>

<template>
    <Head :title="$t('work:title')" />

    <div class="space-y-6 px-4 py-6">
        <div class="flex flex-wrap items-start justify-between gap-4">
            <Heading
                :title="$t('work:title')"
                :description="$t('work:description')"
            />
            <div class="flex flex-wrap gap-2">
                <ShortcutHelp
                    v-model:open="help"
                    :keys="['/', 'c', 'j', 'k', 'x', '?']"
                />
                <Button
                    v-if="rights.includes('work.custom_fields.manage')"
                    as-child
                    variant="outline"
                    ><Link :href="FieldController.index()">{{
                        $t('work:fields.title')
                    }}</Link></Button
                >
                <Button
                    v-if="rights.includes('work.issue_types.manage')"
                    as-child
                    variant="outline"
                    ><Link :href="SettingsController.types()">{{
                        $t('work:types.title')
                    }}</Link></Button
                >
                <Button
                    v-if="creatable.length > 0"
                    data-test="new-task"
                    @click="creating = true"
                    >{{ $t('work:new') }}</Button
                >
            </div>
        </div>
        <ProjectTabs v-if="project" :project="project" current="list" />
        <div class="flex flex-wrap items-end justify-between gap-3">
            <FilterBar
                :filters="kept"
                :query="language ? (filters.pql ?? '') : ''"
                @open="openKept"
            />
            <Button
                size="sm"
                variant="ghost"
                data-test="language"
                @click="change(!language)"
                >{{ language ? $t('work:pql.off') : $t('work:pql.on') }}</Button
            >
        </div>
        <form v-if="language" role="search" @submit.prevent="search">
            <PqlInput
                v-model="pql"
                :error="pqlError ?? undefined"
                @search="search"
            />
        </form>
        <form
            v-else
            class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4"
            role="search"
            @submit.prevent="search"
        >
            <TextField
                v-model="filter.q"
                name="q"
                type="search"
                :label="$t('work:filter.q')"
                :errors="{}"
                :maxlength="200"
            />
            <SelectField
                v-model="filter.project"
                name="project"
                :label="$t('work:field.project')"
                :errors="{}"
                :options="any(named(projects))"
                @update:model-value="otherProject"
            />
            <SelectField
                v-model="filter.state"
                name="state"
                :label="$t('work:field.status')"
                :errors="{}"
                :options="
                    any(
                        ['open', 'todo', 'in_progress', 'done'].map((s) => ({
                            value: s,
                            text: $t(`work:filter.${s}`),
                        })),
                    )
                "
                @update:model-value="search"
            />
            <SelectField
                v-model="filter.assignee"
                name="assignee"
                :label="$t('work:field.assignee')"
                :errors="{}"
                :options="
                    any([
                        { value: 'me', text: $t('work:filter.me') },
                        { value: 'none', text: $t('work:filter.nobody') },
                        ...named(options?.people ?? []),
                    ])
                "
                @update:model-value="search"
            />
            <template v-if="options">
                <SelectField
                    v-model="filter.type"
                    name="type"
                    :label="$t('work:field.issue_type')"
                    :errors="{}"
                    :options="any(named(options.types))"
                    @update:model-value="search"
                />
                <SelectField
                    v-model="filter.sprint"
                    name="sprint"
                    :label="$t('work:field.sprint')"
                    :errors="{}"
                    :options="
                        any([
                            { value: 'none', text: $t('work:none') },
                            ...named(options.sprints),
                        ])
                    "
                    @update:model-value="search"
                />
                <SelectField
                    v-model="filter.label"
                    name="label"
                    :label="$t('work:field.label')"
                    :errors="{}"
                    :options="
                        any(options.labels.map((l) => ({ value: l, text: l })))
                    "
                    @update:model-value="search"
                />
            </template>
            <SelectField
                v-model="filter.sort"
                name="sort"
                :label="$t('work:sort.title')"
                :errors="{}"
                :options="[
                    { value: '', text: $t('work:sort.usual') },
                    ...['updated', 'created', 'due'].map((s) => ({
                        value: s,
                        text: $t(`work:sort.${s}`),
                    })),
                ]"
                @update:model-value="search"
            />
        </form>

        <div class="flex flex-wrap items-center gap-3 text-sm">
            <p class="text-muted-foreground" aria-live="polite">
                {{ $t('work:count', { n: total }) }}
            </p>
            <template v-if="total > 0">
                <a
                    v-for="f in ['xlsx', 'csv']"
                    :key="f"
                    class="text-primary underline-offset-4 hover:underline"
                    :href="
                        SearchController.export.url({
                            query: { ...query(), format: f },
                        })
                    "
                    >{{ $t(`work:export.${f}`) }}</a
                >
            </template>
            <Button
                v-if="selected.length > 0"
                size="sm"
                data-test="bulk"
                @click="changing = true"
                >{{ $t('work:bulk.title', { n: selected.length }) }}</Button
            >
        </div>
        <EmptyState
            v-if="issues.length === 0"
            :title="$t('work:empty')"
            :description="$t('work:empty_hint')"
            :icon="ListTodo"
        />
        <TaskTable
            v-else
            v-model:selected="selected"
            :rows="issues"
            :project="!project"
            :editable="editable"
            :selectable="bulk"
        />
        <nav
            v-if="pages > 1"
            class="flex items-center gap-3 text-sm"
            :aria-label="$t('work:pages', { page, pages })"
        >
            <Button
                size="sm"
                variant="outline"
                :disabled="page <= 1"
                @click="
                    router.get(IssueController.index.url(), query(page - 1))
                "
                >{{ $t('work:previous') }}</Button
            >
            <span>{{ $t('work:pages', { page, pages }) }}</span>
            <Button
                size="sm"
                variant="outline"
                :disabled="page >= pages"
                @click="
                    router.get(IssueController.index.url(), query(page + 1))
                "
                >{{ $t('work:next') }}</Button
            >
        </nav>
    </div>

    <TaskDialog
        v-model:open="creating"
        :projects="creatable"
        :project-id="
            project && props.creatable.includes(project.id) ? project.id : ''
        "
        :options="options"
    />
    <BulkDialog
        v-model:open="changing"
        :ids="selected"
        :options="oneProject ? options : null"
        @done="selected = []"
    />
</template>
