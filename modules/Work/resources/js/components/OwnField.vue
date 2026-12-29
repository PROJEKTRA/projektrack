<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { computed } from 'vue';
import SelectField from '@/components/SelectField.vue';
import TextField from '@/components/TextField.vue';
import { t } from '@/i18n/strings';
import { choiceName } from '../people';
import type { Asked, Named } from '../types';
import ChoiceList from './ChoiceList.vue';

/** The input for one field the company added. */
const props = defineProps<{
    field: Asked;
    people: Named[];
    errors: Record<string, string | undefined>;
}>();
const value = defineModel<string[]>({ required: true });

const one = computed({
    get: () => value.value[0] ?? '',
    set: (v: string | number | null) =>
        (value.value = v === null || v === '' ? [] : [String(v)]),
});
const name = computed(() => `fields.${props.field.id}`);
// A choice no longer offered stays one for the task that has it.
const offered = computed(() =>
    props.field.options.filter((o) => o.active || value.value.includes(o.id)),
);
const choices = computed(() => [
    { value: '', text: t('work:none') },
    ...(props.field.kind === 'user' ? props.people : offered.value).map(
        (o) => ({ value: o.id, text: choiceName(o) }),
    ),
]);
</script>

<template>
    <ChoiceList
        v-if="field.kind === 'multi_select'"
        v-model="value"
        :name="name"
        :label="field.name"
        :error="errors[name]"
        :options="offered"
    />
    <SelectField
        v-else-if="field.kind === 'select' || field.kind === 'user'"
        v-model="one"
        :name="name"
        :label="field.name"
        :errors="errors"
        :options="choices"
    />
    <TextField
        v-else
        v-model="one"
        :name="name"
        :type="field.kind === 'date' ? 'date' : 'text'"
        :decimal="field.kind === 'number'"
        :label="field.name"
        :errors="errors"
        :maxlength="500"
        :required="field.required"
        autocomplete="off"
    />
</template>
