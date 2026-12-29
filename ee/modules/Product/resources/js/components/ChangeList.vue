<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    Proprietary. Not part of the Community Edition.
-->
<script setup lang="ts">
import { ChevronRight } from '@lucide/vue';
import { formatDateTime, formatDay } from '@/i18n/formats';
import { hasString, t } from '@/i18n/strings';
import type { Change } from '../types';

/** What changed, when and by whom, newest first. */
const props = defineProps<{ changes: Change[]; kind: string }>();

function value(change: Change, text: string | null): string {
    if (text === null || text === '') {
        return t('product:history.nothing');
    }

    const word = [
        `product:${props.kind}.${change.field}.${text}`,
        `product:${change.field}.${text}`,
    ].find(hasString);

    if (word) {
        return t(word);
    }

    return /^\d{4}-\d{2}-\d{2}$/.test(text) ? formatDay(text) : text;
}
</script>

<template>
    <details v-if="changes.length" class="rounded-card border bg-card">
        <summary class="cursor-pointer px-5 py-3 text-sm font-medium">
            {{ $t('product:history.title') }}
        </summary>
        <ol class="divide-y border-t text-sm">
            <li
                v-for="c in changes"
                :key="c.id"
                class="flex flex-wrap gap-x-3 gap-y-1 px-5 py-2"
            >
                <span class="text-muted-foreground"
                    ><bdi>{{ formatDateTime(c.at) }}</bdi> ·
                    <bdi>{{ c.by }}</bdi></span
                >
                <span v-if="c.field === 'created'">{{
                    $t('product:history.created')
                }}</span>
                <span v-else class="min-w-0"
                    >{{ $t(`product:field.${c.field}`) }}:
                    <bdi class="text-muted-foreground line-through">{{
                        value(c, c.old)
                    }}</bdi>
                    <ChevronRight
                        class="mx-1 inline size-3.5"
                        aria-hidden="true"
                    />
                    <bdi>{{ value(c, c.new) }}</bdi></span
                >
            </li>
        </ol>
    </details>
</template>
