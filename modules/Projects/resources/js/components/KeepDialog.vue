<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { computed } from 'vue';
import TemplateController from '@/actions/Modules/Projects/Http/TemplateController';
import FormDialog from '@/components/FormDialog.vue';
import TextField from '@/components/TextField.vue';

const props = defineProps<{ project: { id: string; name: string } }>();
const open = defineModel<boolean>('open', { required: true });

const form = useForm({ name: props.project.name, description: '' });
const errors = computed(
    () => form.errors as Record<string, string | undefined>,
);

function submit(): void {
    form.post(TemplateController.keep.url(props.project.id), {
        preserveScroll: true,
        onSuccess: () => (open.value = false),
    });
}
</script>

<template>
    <FormDialog
        v-model:open="open"
        :title="$t('projects:templates.keep')"
        :description="$t('projects:templates.keep_hint')"
        :save="$t('projects:save')"
        :processing="form.processing"
        @submit="submit"
    >
        <TextField
            v-model="form.name"
            name="name"
            :label="$t('projects:field.name')"
            :errors="errors"
            :maxlength="191"
            required
        />
        <TextField
            v-model="form.description"
            name="description"
            :label="$t('projects:templates.about')"
            :errors="errors"
            :maxlength="500"
        />
    </FormDialog>
</template>
