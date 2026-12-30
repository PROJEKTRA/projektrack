<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import IssueController from '@/actions/Modules/Work/Http/IssueController';
import FormDialog from '@/components/FormDialog.vue';
import InputError from '@/components/InputError.vue';
import SelectField from '@/components/SelectField.vue';
import TextField from '@/components/TextField.vue';
import { t } from '@/i18n/strings';
import { formatHours, parseHours } from '@/lib/hours';
import type { Details, Named, Options } from '../types';
import NewProject from './NewProject.vue';
import OwnField from './OwnField.vue';
import { choiceName } from '../people';
import TextArea from './TextArea.vue';

/** A new task, or all fields of one that is there. */
const props = defineProps<{
    /** Projects to choose from; not needed for a task that is there. */
    projects?: Named[];
    projectId?: string;
    options: Options | null;
    issue?: Details;
    /** What a new task starts with, typed in the quick line. */
    title?: string;
    parentId?: string;
    sprintId?: string;
    /** Given to who may start a project: it can be made right here (BL-092). */
    newProject?: {
        companies: { value: string; text: string }[];
        currency: string;
    } | null;
}>();
const open = defineModel<boolean>('open', { required: true });

const project = ref(props.projectId ?? '');
const loaded = ref<Options | null>(props.options);
const form = useForm(values());

function values() {
    const i = props.issue;

    return {
        version: i?.version ?? null,
        title: i?.title ?? props.title ?? '',
        issue_type_id: i?.type_id ?? '',
        parent_id: i?.parent_id ?? props.parentId ?? '',
        description: i?.description ?? '',
        priority: i?.priority ?? 'normal',
        assignee_id: i?.assignee?.id ?? '',
        work_package_id: i?.work_package?.id ?? '',
        sprint_id: i?.sprint_id ?? props.sprintId ?? '',
        release_id: i?.release?.id ?? '',
        size: i?.size ?? '',
        points: i?.points ?? '',
        estimate: i?.estimate_minutes ? formatHours(i.estimate_minutes) : '',
        start_date: i?.start_date ?? '',
        due_date: i?.due_date ?? '',
        labels: i?.labels.join(', ') ?? '',
        fields: Object.fromEntries(
            (i?.fields ?? []).map((f) => [f.id, [...f.values]]),
        ) as Record<string, string[]>,
    };
}

const type = computed(() =>
    loaded.value?.types.find((x) => x.id === form.issue_type_id),
);
const own = computed(() =>
    (loaded.value?.fields ?? []).filter(
        (f) => !f.type_ids || f.type_ids.includes(form.issue_type_id),
    ),
);
const choices = (list: Named[] | undefined, now: Named | null = null) => [
    { value: '', text: t('work:none') },
    // What the task has now stays a choice, also when it is no longer offered.
    ...(now && !list?.some((x) => x.id === now.id)
        ? [now, ...(list ?? [])]
        : (list ?? [])
    ).map((x) => ({ value: x.id, text: choiceName(x) })),
];
const parents = computed(() =>
    (loaded.value?.parents ?? []).filter(
        (p) =>
            p.level === (type.value?.level ?? 0) + 1 &&
            p.id !== props.issue?.id,
    ),
);
const types = computed(() => {
    const list = (loaded.value?.types ?? []).map((x) => ({
        value: x.id,
        text: x.name,
    }));
    const i = props.issue;

    return i && !list.some((x) => x.value === i.type_id)
        ? [{ value: i.type_id, text: i.type }, ...list]
        : list;
});

/** A usual task at first; a part, where the parent is work itself. */
function firstType(): void {
    if (props.issue || !loaded.value) {
        return;
    }

    const parent = loaded.value.parents.find((p) => p.id === props.parentId);
    const list = loaded.value.types.filter(
        (x) => x.level === (parent ? parent.level - 1 : 0),
    );
    form.issue_type_id =
        (list[1] ?? list[0] ?? loaded.value.types[0])?.id ?? '';
}

async function load(): Promise<void> {
    loaded.value = null;

    if (project.value === '') {
        return;
    }

    if (project.value === props.projectId && props.options) {
        loaded.value = props.options;
    } else {
        const response = await fetch(
            IssueController.options.url(project.value),
            { headers: { Accept: 'application/json' } },
        );
        loaded.value = response.ok
            ? ((await response.json()) as Options)
            : null;
    }

    firstType();
}

/** The project just made: chosen, with its own types and people. */
function choose(id: string): void {
    project.value = id;
    void load();
}

watch(open, (now) => {
    if (now) {
        project.value = props.projectId ?? '';
        Object.assign(form, values());
        form.clearErrors();
        void load();
    }
});

function save(): void {
    const minutes =
        form.estimate.trim() === '' ? null : parseHours(form.estimate);

    if (form.estimate.trim() !== '' && !minutes) {
        form.setError('estimate', t('work:errors.estimate'));

        return;
    }

    const request = form.transform(({ release_id, size, ...data }) => ({
        ...data,
        // Who sees no releases sends none, so that none is taken away.
        ...(loaded.value?.releases ? { release_id } : {}),
        ...(loaded.value?.sizes ? { size } : {}),
        points: data.points.trim().replace(',', '.'),
        estimate_minutes: minutes,
        labels: data.labels.split(',').filter((l) => l.trim() !== ''),
        fields: Object.fromEntries(
            own.value.map((f) => {
                const given = data.fields[f.id] ?? [];

                return [
                    f.id,
                    f.kind === 'multi_select' ? given : (given[0] ?? null),
                ];
            }),
        ),
        // A parent chosen for another type before is not one any more.
        parent_id:
            data.parent_id === props.issue?.parent_id ||
            parents.value.some((p) => p.id === data.parent_id)
                ? data.parent_id
                : '',
    }));
    const done = {
        preserveScroll: true,
        onSuccess: () => (open.value = false),
    };

    if (props.issue) {
        request.patch(IssueController.update.url(props.issue.id), done);
    } else if (project.value !== '') {
        request.post(IssueController.store.url(project.value), done);
    }
}

const errors = computed(
    () => form.errors as Record<string, string | undefined>,
);
</script>

<template>
    <FormDialog
        v-model:open="open"
        :title="issue ? $t('work:edit', { key: issue.key }) : $t('work:new')"
        :save="issue ? $t('core:common.save') : loaded ? $t('work:new') : ''"
        :processing="form.processing"
        @submit="save"
    >
        <InputError class="sm:col-span-2" :message="errors.version" />
        <SelectField
            v-if="projects && !issue"
            v-model="project"
            class="sm:col-span-2"
            name="project"
            :label="$t('work:field.project')"
            :errors="{}"
            :options="[
                { value: '', text: $t('work:choose') },
                ...projects.map((p) => ({ value: p.id, text: p.name })),
            ]"
            @update:model-value="load"
        />
        <NewProject
            v-if="newProject && projects && !issue"
            v-bind="newProject"
            class="sm:col-span-2"
            @created="choose"
        />
        <template v-if="loaded">
            <TextField
                v-model="form.title"
                class="sm:col-span-2"
                name="title"
                :label="$t('work:field.title')"
                :errors="errors"
                :maxlength="255"
                required
            />
            <SelectField
                v-model="form.issue_type_id"
                name="issue_type_id"
                :label="$t('work:field.issue_type')"
                :errors="errors"
                :options="types"
            />
            <SelectField
                v-model="form.parent_id"
                name="parent_id"
                :label="$t('work:field.parent')"
                :errors="errors"
                :options="
                    choices(
                        parents,
                        issue?.parent && type?.level === issue.level
                            ? {
                                  id: issue.parent.id,
                                  name: `${issue.parent.key} ${issue.parent.title}`,
                              }
                            : null,
                    )
                "
            />
            <TextArea
                v-model="form.description"
                class="sm:col-span-2"
                name="description"
                :people="loaded.people"
                :label="$t('work:field.description')"
                :error="errors.description"
                :rows="6"
                :maxlength="50000"
            />
            <SelectField
                v-model="form.priority"
                name="priority"
                :label="$t('work:field.priority')"
                :errors="errors"
                :options="
                    loaded.priorities.map((p) => ({
                        value: p,
                        text: $t(`work:priority.${p}`),
                    }))
                "
            />
            <SelectField
                v-model="form.assignee_id"
                name="assignee_id"
                :label="$t('work:field.assignee')"
                :errors="errors"
                :options="choices(loaded.people, issue?.assignee)"
            />
            <SelectField
                v-model="form.work_package_id"
                name="work_package_id"
                :label="$t('work:field.work_package')"
                :hint="$t('core:what.vs.package_task')"
                :errors="errors"
                :options="choices(loaded.packages, issue?.work_package)"
            />
            <SelectField
                v-if="(type?.level ?? 0) === 0"
                v-model="form.sprint_id"
                name="sprint_id"
                :label="$t('work:field.sprint')"
                :errors="errors"
                :options="choices(loaded.sprints, issue?.sprint)"
            />
            <SelectField
                v-if="loaded.releases && (type?.level ?? 0) >= 0"
                v-model="form.release_id"
                name="release_id"
                :label="$t('work:field.release')"
                :errors="errors"
                :options="choices(loaded.releases, issue?.release)"
            />
            <TextField
                v-model="form.estimate"
                name="estimate"
                :label="$t('work:field.estimate')"
                :errors="errors"
                autocomplete="off"
            />
            <SelectField
                v-if="loaded.sizes"
                v-model="form.size"
                name="size"
                :label="$t('work:field.size')"
                :errors="errors"
                :options="[
                    { value: '', text: $t('work:none') },
                    ...loaded.sizes.map((s) => ({ value: s, text: s })),
                ]"
            />
            <TextField
                v-model="form.points"
                name="points"
                inputmode="decimal"
                :label="$t('work:field.points')"
                :errors="errors"
                autocomplete="off"
            />
            <TextField
                v-model="form.start_date"
                name="start_date"
                type="date"
                :label="$t('work:field.start_date')"
                :errors="errors"
            />
            <TextField
                v-model="form.due_date"
                name="due_date"
                type="date"
                :label="$t('work:field.due_date')"
                :errors="errors"
            />
            <TextField
                v-model="form.labels"
                class="sm:col-span-2"
                name="labels"
                :label="$t('work:field.labels_hint')"
                :errors="errors"
                autocomplete="off"
            />
            <OwnField
                v-for="f in own"
                :key="f.id"
                :model-value="form.fields[f.id] ?? []"
                :field="f"
                :people="loaded.people"
                :errors="errors"
                @update:model-value="form.fields[f.id] = $event"
            />
        </template>
    </FormDialog>
</template>
