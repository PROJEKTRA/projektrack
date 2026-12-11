<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { ListTodo } from '@lucide/vue';
import { computed, reactive, ref } from 'vue';
import FieldController from '@/actions/Modules/Work/Http/FieldController';
import IssueController from '@/actions/Modules/Work/Http/IssueController';
import SettingsController from '@/actions/Modules/Work/Http/SettingsController';
import EmptyState from '@/components/EmptyState.vue';
import Heading from '@/components/Heading.vue';
import SelectField from '@/components/SelectField.vue';
import TextField from '@/components/TextField.vue';
import { Button } from '@/components/ui/button';
import { t } from '@/i18n/strings';
import ProjectTabs from '../components/ProjectTabs.vue';
import TaskDialog from '../components/TaskDialog.vue';
import TaskTable from '../components/TaskTable.vue';
import type { Named, Options, Project, Row } from '../types';

const props = defineProps<{
    projects: Named[];
    project: Project | null;
    creatable: string[];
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

function query(page = 1): Record<string, string> {
    const given = Object.entries(filter).filter(([, v]) => v !== '');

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
        <form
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

        <p class="text-sm text-muted-foreground" aria-live="polite">
            {{ $t('work:count', { n: total }) }}
        </p>
        <EmptyState
            v-if="issues.length === 0"
            :title="$t('work:empty')"
            :description="$t('work:empty_hint')"
            :icon="ListTodo"
        />
        <TaskTable v-else :rows="issues" :project="!project" />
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
</template>
