<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { computed } from 'vue';

/**
 * Ranked bars of one series, each with its name and its value written out, so
 * nothing rests on colour or on hovering. Values from zero; the longest bar
 * fills the track.
 */
const props = defineProps<{
    title: string;
    rows: { label: string; value: number }[];
    format: (value: number) => string;
}>();

const largest = computed(() =>
    Math.max(1, ...props.rows.map((r) => Math.max(0, r.value))),
);
</script>

<template>
    <section class="space-y-2">
        <h3 class="text-sm font-medium">{{ title }}</h3>
        <ul class="space-y-1.5" :aria-label="title">
            <li
                v-for="r in rows"
                :key="r.label"
                class="grid grid-cols-[minmax(0,10rem)_1fr_auto] items-center gap-2 text-sm"
                data-test="bar-row"
            >
                <span class="truncate" :title="r.label">{{ r.label }}</span>
                <span class="h-4 rounded-e-sm bg-transparent">
                    <span
                        class="block h-full rounded-e-[4px] bg-[#257de0] dark:bg-[#338ced]"
                        :style="{
                            inlineSize: `${(Math.max(0, r.value) / largest) * 100}%`,
                        }"
                    />
                </span>
                <bdi class="text-muted-foreground tabular-nums">{{
                    format(r.value)
                }}</bdi>
            </li>
        </ul>
    </section>
</template>
