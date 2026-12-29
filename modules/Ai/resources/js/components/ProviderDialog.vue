<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import AiController from '@/actions/Modules/Ai/Http/AiController';
import FormDialog from '@/components/FormDialog.vue';
import SelectField from '@/components/SelectField.vue';
import TextField from '@/components/TextField.vue';
import type { Provider } from '../types';

const props = defineProps<{ provider: Provider | null; currency: string }>();
const emit = defineEmits<{ close: [] }>();

const form = useForm({
    name: props.provider?.name ?? '',
    kind: props.provider?.kind ?? 'chat',
    url: props.provider?.url ?? '',
    model: props.provider?.model ?? '',
    api_key: '',
    input_price: props.provider?.input_price ?? '',
    output_price: props.provider?.output_price ?? '',
});

function save(): void {
    const options = {
        preserveScroll: true,
        onSuccess: () => emit('close'),
    };

    if (props.provider) {
        form.put(AiController.change.url(props.provider.id), options);
    } else {
        form.post(AiController.store.url(), options);
    }
}
</script>

<template>
    <FormDialog
        :open="true"
        :title="provider ? $t('ai:provider.edit_title') : $t('ai:provider.add')"
        :description="$t('ai:provider.help')"
        :save="$t('core:common.save')"
        :processing="form.processing"
        @update:open="$event || emit('close')"
        @submit="save"
    >
        <TextField
            v-model="form.name"
            name="name"
            :label="$t('ai:provider.name')"
            :errors="form.errors"
            :maxlength="120"
            required
        />
        <SelectField
            v-model="form.kind"
            name="kind"
            :label="$t('ai:provider.kind')"
            :errors="form.errors"
            :options="[
                { value: 'chat', text: $t('ai:kind.chat') },
                { value: 'messages', text: $t('ai:kind.messages') },
            ]"
        />
        <TextField
            v-model="form.url"
            class="sm:col-span-2"
            name="url"
            :label="$t('ai:provider.url')"
            :errors="form.errors"
            :maxlength="500"
            required
        />
        <TextField
            v-model="form.model"
            name="model"
            :label="$t('ai:provider.model')"
            :errors="form.errors"
            :maxlength="120"
            required
        />
        <TextField
            v-model="form.api_key"
            name="api_key"
            type="password"
            autocomplete="off"
            :label="
                provider?.key_print
                    ? $t('ai:provider.key_keep')
                    : $t('ai:provider.key')
            "
            :errors="form.errors"
            :maxlength="500"
        />
        <TextField
            v-model="form.input_price"
            name="input_price"
            inputmode="decimal"
            :label="$t('ai:provider.input_price', { currency })"
            :errors="form.errors"
        />
        <TextField
            v-model="form.output_price"
            name="output_price"
            inputmode="decimal"
            :label="$t('ai:provider.output_price', { currency })"
            :errors="form.errors"
        />
    </FormDialog>
</template>
