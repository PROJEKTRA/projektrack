<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { useForm, usePage } from '@inertiajs/vue3';
import { computed, watch } from 'vue';
import SearchController from '@/actions/Modules/Work/Http/SearchController';
import FormDialog from '@/components/FormDialog.vue';
import InputError from '@/components/InputError.vue';
import SelectField from '@/components/SelectField.vue';
import TextField from '@/components/TextField.vue';
import { t } from '@/i18n/strings';
import type { Named, Options } from '../types';
import { choiceName } from '../people';

/** The same change on every chosen task. Left alone, a field stays as it is. */
const props = defineProps<{
    ids: string[];
    /** Of the project, when all tasks are of one. */
    options: Options | null;
}>();
const open = defineModel<boolean>('open', { required: true });
const emit = defineEmits<{ done: [] }>();

const KEEP = 'keep';
const me = computed(() => usePage().props.auth.user);
const form = useForm({
    status: KEEP,
    assignee_id: KEEP,
    priority: KEEP,
    sprint_id: KEEP,
    release_id: KEEP,
    work_package_id: KEEP,
    issue_type_id: KEEP,
    start_date: '',
    due_date: '',
    shift_days: '',
    add_labels: '',
    remove_labels: '',
});

watch(open, (now) => {
    if (now) {
        form.reset();
        form.clearErrors();
    }
});

const list = (text: string) => text.split(',').filter((l) => l.trim() !== '');
const stays = (more: Named[], none: boolean) => [
    { value: KEEP, text: t('work:bulk.keep') },
    ...(none ? [{ value: '', text: t('work:none') }] : []),
    ...more.map((x) => ({ value: x.id, text: choiceName(x) })),
];

function save(): void {
    form.transform((data) => ({
        ids: props.ids,
        ...Object.fromEntries(
            (
                [
                    'status',
                    'assignee_id',
                    'priority',
                    'sprint_id',
                    'release_id',
                    'work_package_id',
                    'issue_type_id',
                ] as const
            )
                .filter((k) => data[k] !== KEEP)
                .map((k) => [k, data[k] || null]),
        ),
        ...(data.start_date ? { start_date: data.start_date } : {}),
        ...(data.due_date ? { due_date: data.due_date } : {}),
        ...(data.shift_days !== '' ? { shift_days: data.shift_days } : {}),
        add_labels: list(data.add_labels),
        remove_labels: list(data.remove_labels),
    })).post(SearchController.bulk.url(), {
        preserveScroll: true,
        preserveState: true,
        onSuccess: () => {
            open.value = false;
            emit('done');
        },
    });
}

const errors = computed(
    () => form.errors as Record<string, string | undefined>,
);
</script>

<template>
    <FormDialog
        v-model:open="open"
        :title="$t('work:bulk.title', { n: ids.length })"
        :description="$t('work:bulk.description')"
        :save="$t('core:common.save')"
        :processing="form.processing"
        @submit="save"
    >
        <InputError class="sm:col-span-2" :message="errors.ids" />
        <SelectField
            v-if="options"
            v-model="form.status"
            name="status"
            :label="$t('work:field.status')"
            :errors="errors"
            :options="stays(options.statuses, false)"
        />
        <SelectField
            v-model="form.assignee_id"
            name="assignee_id"
            :label="$t('work:field.assignee')"
            :errors="errors"
            :options="
                stays(
                    options?.people ?? [
                        { id: String(me.id), name: $t('work:filter.me') },
                    ],
                    true,
                )
            "
        />
        <SelectField
            v-model="form.priority"
            name="priority"
            :label="$t('work:field.priority')"
            :errors="errors"
            :options="
                stays(
                    ['highest', 'high', 'normal', 'low', 'lowest'].map((p) => ({
                        id: p,
                        name: $t(`work:priority.${p}`),
                    })),
                    false,
                )
            "
        />
        <SelectField
            v-if="options"
            v-model="form.issue_type_id"
            name="issue_type_id"
            :label="$t('work:field.issue_type')"
            :errors="errors"
            :options="stays(options.types, false)"
        />
        <SelectField
            v-if="options"
            v-model="form.sprint_id"
            name="sprint_id"
            :label="$t('work:field.sprint')"
            :errors="errors"
            :options="stays(options.sprints, true)"
        />
        <SelectField
            v-if="options?.releases"
            v-model="form.release_id"
            name="release_id"
            :label="$t('work:field.release')"
            :errors="errors"
            :options="stays(options.releases, true)"
        />
        <SelectField
            v-if="options"
            v-model="form.work_package_id"
            name="work_package_id"
            :label="$t('work:field.work_package')"
            :errors="errors"
            :options="stays(options.packages, true)"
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
            v-model="form.shift_days"
            name="shift_days"
            type="number"
            step="1"
            min="-365"
            max="365"
            :label="$t('work:bulk.shift')"
            :errors="errors"
        />
        <TextField
            v-model="form.add_labels"
            name="add_labels"
            :label="$t('work:bulk.add_labels')"
            :errors="errors"
            autocomplete="off"
        />
        <TextField
            v-model="form.remove_labels"
            name="remove_labels"
            :label="$t('work:bulk.remove_labels')"
            :errors="errors"
            autocomplete="off"
        />
    </FormDialog>
</template>
