<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import SelectField from '@/components/SelectField.vue';
import { t, useStrings } from '@/i18n/strings';
import { currencyChoices } from '@/lib/currencies';

defineProps<{
    name: string;
    label: string;
    errors: Record<string, string | undefined>;
}>();

const value = defineModel<string>({ required: true });
const { locale } = useStrings();

// A value the field held (stored currency, base currency) stays selectable.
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
    currencyChoices(locale.value, kept.value).map(({ code, name }) => ({
        value: code,
        text: name === code ? code : t('core:common.code_name', { code, name }),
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
