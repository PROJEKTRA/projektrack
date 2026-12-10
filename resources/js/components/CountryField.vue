<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import SelectField from '@/components/SelectField.vue';
import { useStrings } from '@/i18n/strings';
import { countryChoices } from '@/lib/countries';

defineProps<{
    name: string;
    label: string;
    errors: Record<string, string | undefined>;
}>();

const value = defineModel<string>({ required: true });
const { locale } = useStrings();

// A stored code that is not in the list stays visible, so nothing is lost.
const kept = ref<string[]>([]);
watch(
    value,
    (code) => {
        if (code && !kept.value.includes(code)) {
            kept.value.push(code);
        }
    },
    { immediate: true },
);

const options = computed(() =>
    countryChoices(locale.value, kept.value).map(({ code, name }) => ({
        value: code,
        text: name,
    })),
);
</script>

<template>
    <SelectField
        v-model="value"
        :name="name"
        :label="label"
        :errors="errors"
        :options="options"
    />
</template>
