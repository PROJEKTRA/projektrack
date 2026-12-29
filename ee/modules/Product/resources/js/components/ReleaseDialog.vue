<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    Proprietary. Not part of the Community Edition.
-->
<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { computed, watch } from 'vue';
import ReleaseController from '@/actions/Modules/Product/Http/ReleaseController';
import FormDialog from '@/components/FormDialog.vue';
import InputError from '@/components/InputError.vue';
import SelectField from '@/components/SelectField.vue';
import TextareaField from '@/components/TextareaField.vue';
import TextField from '@/components/TextField.vue';
import type { Errors, Release } from '../types';

const props = defineProps<{ productId: string; release: Release | null }>();
const open = defineModel<boolean>('open', { required: true });

const form = useForm({
    name: '',
    version: '',
    description: '',
    state: 'planned',
    starts_on: '',
    planned_on: '',
});
const errors = computed(() => form.errors as Errors);

watch(open, (now) => {
    if (now) {
        form.clearErrors();
        form.name = props.release?.name ?? '';
        form.version = props.release?.version ?? '';
        form.description = props.release?.description ?? '';
        form.state = props.release?.state ?? 'planned';
        form.starts_on = props.release?.starts_on ?? '';
        form.planned_on = props.release?.planned_on ?? '';
    }
});

function save(): void {
    const done = {
        preserveScroll: true,
        onSuccess: () => (open.value = false),
    };

    if (props.release) {
        form.put(
            ReleaseController.update.url([props.productId, props.release.id]),
            done,
        );
    } else {
        form.post(ReleaseController.store.url(props.productId), done);
    }
}
</script>

<template>
    <FormDialog
        v-model:open="open"
        :title="
            release ? $t('product:release.edit') : $t('product:release.create')
        "
        :save="$t('core:common.save')"
        :processing="form.processing"
        @submit="save"
    >
        <InputError
            class="sm:col-span-2"
            :message="errors.release ?? errors.product"
        />
        <TextField
            v-model="form.name"
            name="name"
            :label="$t('product:field.name')"
            :errors="errors"
            :maxlength="120"
            required
        />
        <TextField
            v-model="form.version"
            name="version"
            :label="$t('product:field.version')"
            :hint="$t('product:field.version_hint')"
            :errors="errors"
            :maxlength="40"
        />
        <TextField
            v-model="form.starts_on"
            name="starts_on"
            type="date"
            :label="$t('product:field.starts_on')"
            :errors="errors"
        />
        <TextField
            v-model="form.planned_on"
            name="planned_on"
            type="date"
            :label="$t('product:field.planned_on')"
            :errors="errors"
        />
        <SelectField
            v-model="form.state"
            name="state"
            :label="$t('product:field.state')"
            :errors="errors"
            :options="
                ['planned', 'in_progress'].map((s) => ({
                    value: s,
                    text: $t(`product:release.state.${s}`),
                }))
            "
        />
        <TextareaField
            v-model="form.description"
            class="sm:col-span-2"
            name="description"
            :label="$t('product:field.description')"
            :errors="errors"
            :rows="3"
            :maxlength="5000"
        />
    </FormDialog>
</template>
