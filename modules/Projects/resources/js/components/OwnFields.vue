<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
// The own fields of the company in a window: of a project (BL-052), a work package (S-1811) or a contract (S-1812).
import InputError from '@/components/InputError.vue';
import SelectField from '@/components/SelectField.vue';
import TextField from '@/components/TextField.vue';
import { t } from '@/i18n/strings';
import type { CustomField } from '../types';

defineProps<{
    fields: CustomField[];
    errors: Record<string, string | undefined>;
}>();
/** What stands in them, by field id. */
const values = defineModel<Record<string, string>>({ required: true });
</script>

<template>
    <template v-for="field in fields" :key="field.id">
        <SelectField
            v-if="field.type === 'select'"
            v-model="values[field.id]"
            :name="`fields.${field.id}`"
            :label="field.name"
            :errors="errors"
            :options="[
                { value: '', text: t('projects:choose') },
                ...field.options.map((value) => ({ value, text: value })),
            ]"
        />
        <TextField
            v-else
            v-model="values[field.id]"
            :name="`fields.${field.id}`"
            :decimal="field.type === 'number'"
            :type="field.type === 'date' ? 'date' : 'text'"
            :label="field.name"
            :maxlength="255"
            :errors="errors"
            :required="field.required"
        />
    </template>
    <InputError class="sm:col-span-2" :message="errors.fields" />
</template>
