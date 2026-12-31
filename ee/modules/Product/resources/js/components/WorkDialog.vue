<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    Proprietary. Not part of the Community Edition.
-->
<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { computed, watch } from 'vue';
import IdeaController from '@/actions/Modules/Product/Http/IdeaController';
import FormDialog from '@/components/FormDialog.vue';
import SelectField from '@/components/SelectField.vue';
import TextareaField from '@/components/TextareaField.vue';
import TextField from '@/components/TextField.vue';
import { Checkbox } from '@/components/ui/checkbox';
import { t } from '@/i18n/strings';
import type { Errors, Idea } from '../types';

/** Makes a task, an epic or an initiative of an idea; title and text can be changed first (S-2073). */
const props = defineProps<{
    productId: string;
    idea: Idea;
    /** Projects of the product the person may make tasks in. */
    projects: {
        id: string;
        name: string;
        types: { id: string; name: string; level: number }[];
    }[];
    /** May make an initiative. */
    plan: boolean;
}>();
const open = defineModel<boolean>('open', { required: true });

const form = useForm({
    project_id: '',
    type_id: '',
    title: '',
    description: '',
    plan: false,
});
const errors = computed(() => form.errors as Errors);
const types = computed(
    () => props.projects.find((p) => p.id === form.project_id)?.types ?? [],
);

/** An idea is mostly larger than a task: an epic is proposed where there is one. */
function propose(): void {
    form.type_id =
        (types.value.find((x) => x.level === 1) ?? types.value[0])?.id ?? '';
}

watch(open, (now) => {
    if (now) {
        form.clearErrors();
        form.project_id = props.projects[0]?.id ?? '';
        form.title = props.idea.title;
        form.description = props.idea.description ?? '';
        form.plan = false;
        propose();
    }
});
watch(() => form.project_id, propose);

function save(): void {
    form.post(IdeaController.make.url([props.productId, props.idea.id]), {
        preserveScroll: true,
        onSuccess: () => (open.value = false),
    });
}
</script>

<template>
    <FormDialog
        v-model:open="open"
        :title="$t('product:idea.make')"
        :save="$t('product:idea.make')"
        :processing="form.processing"
        @submit="save"
    >
        <SelectField
            v-model="form.project_id"
            name="project_id"
            :label="$t('product:idea.where')"
            :errors="errors"
            :options="[
                ...projects.map((p) => ({ value: p.id, text: p.name })),
                ...(plan
                    ? [{ value: '', text: t('product:idea.as_initiative') }]
                    : []),
            ]"
        />
        <SelectField
            v-if="types.length"
            v-model="form.type_id"
            name="type_id"
            :label="$t('product:idea.type')"
            :errors="errors"
            :options="types.map((x) => ({ value: x.id, text: x.name }))"
        />
        <TextField
            v-model="form.title"
            class="sm:col-span-2"
            name="title"
            :label="$t('product:field.title')"
            :errors="errors"
            :maxlength="200"
            required
        />
        <TextareaField
            v-model="form.description"
            class="sm:col-span-2"
            name="description"
            :label="$t('product:field.description')"
            :errors="errors"
            :rows="5"
            :maxlength="16000"
        />
        <label
            v-if="['new', 'considered'].includes(idea.state)"
            class="flex items-center gap-2 text-sm sm:col-span-2"
            ><Checkbox
                :model-value="form.plan"
                @update:model-value="form.plan = $event === true"
            />{{ $t('product:idea.plan') }}</label
        >
    </FormDialog>
</template>
