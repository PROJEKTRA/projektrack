<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { computed } from 'vue';
import { formatsMeta } from '@/i18n/formats';
import { phone } from '../phone';

const props = defineProps<{
    typed: string;
    /** Where the contact is, for a number without a country code. */
    country?: string;
}>();

const number = computed(() =>
    phone(props.typed, props.country, formatsMeta().locale),
);
</script>

<template>
    <a
        v-if="number.href"
        :href="number.href"
        class="underline-offset-4 hover:underline"
        ><bdi dir="ltr">{{ number.text }}</bdi></a
    >
    <bdi v-else>{{ number.text }}</bdi>
</template>
