<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    Proprietary. Not part of the Community Edition.
-->
<script setup lang="ts">
import { usePage } from '@inertiajs/vue3';
import { computed } from 'vue';

/** Nothing new can be sent in the portal: how the customer reaches the company instead, without a reason (S-1998). */
const help = computed(() => usePage<{ help?: string | null }>().props.help);
const href = computed(() =>
    help.value && !help.value.includes('://')
        ? `mailto:${help.value}`
        : help.value,
);
</script>

<template>
    <p class="rounded-lg border p-4 text-sm" role="note" data-test="closed">
        {{ $t('servicedesk:portal.closed') }}
        <a
            v-if="href"
            class="break-all text-link underline-offset-4 hover:underline"
            :href="href"
            rel="noreferrer"
            ><bdi>{{ help }}</bdi></a
        >
    </p>
</template>
