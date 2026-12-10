<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { computed } from 'vue';
import SelectField from '@/components/SelectField.vue';
import TextField from '@/components/TextField.vue';
import { t } from '@/i18n/strings';
import { regionChoices } from '@/lib/regions';

const props = defineProps<{
    name: string;
    label: string;
    errors: Record<string, string | undefined>;
    /** Country of the address: a list for some countries, free text for the others. */
    country: string | null | undefined;
}>();

const value = defineModel<string | null>({ required: true });

const choices = computed(() => regionChoices(props.country, value.value));
const selected = computed({
    get: () => value.value ?? '',
    set: (region: string) => (value.value = region === '' ? null : region),
});
const options = computed(() => [
    { value: '', text: t('core:common.region_none') },
    ...(choices.value ?? []).map((region) => ({ value: region, text: region })),
]);
</script>

<template>
    <SelectField
        v-if="choices"
        v-model="selected"
        :name="name"
        :label="label"
        :errors="errors"
        :options="options"
    />
    <TextField
        v-else
        v-model="value"
        :name="name"
        :label="label"
        :errors="errors"
        :maxlength="120"
    />
</template>
