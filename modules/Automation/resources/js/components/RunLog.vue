<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { Check, X } from '@lucide/vue';
import type { Entry } from '../types';

/** What the steps did, or would do. */
defineProps<{ log: Entry[] }>();
</script>

<template>
    <ol class="space-y-1 text-sm">
        <li v-for="(e, i) in log" :key="i" class="flex items-start gap-2">
            <component
                :is="e.ok ? Check : X"
                class="mt-0.5 size-4 shrink-0"
                :class="e.ok ? 'text-muted-foreground' : 'text-destructive'"
                aria-hidden="true"
            />
            <span class="sr-only">{{
                e.ok ? $t('automation:log.ok') : $t('automation:log.failed')
            }}</span>
            <bdi class="whitespace-pre-line">{{ e.what }}</bdi>
        </li>
    </ol>
</template>
