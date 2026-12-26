<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
// What happened last in the projects of the person (S-1810).
import { Link } from '@inertiajs/vue3';
import { formatDateTime } from '@/i18n/formats';

defineProps<{
    events: {
        id: string;
        at: string;
        actor: string | null;
        /** Shown where there is no name, for example for the program itself. */
        by: string;
        text: string;
        kind: string;
        object: string | null;
        place: string;
        href: string;
    }[];
}>();
</script>

<template>
    <section
        class="space-y-3 rounded-card border bg-card p-5"
        data-test="project-events"
    >
        <h2 class="text-lg font-semibold">
            {{ $t('core:dashboard.events') }}
        </h2>
        <ul class="divide-y">
            <li v-for="e in events" :key="e.id">
                <Link
                    :href="e.href"
                    class="flex flex-wrap items-baseline justify-between gap-x-4 gap-y-0.5 rounded-input px-2 py-2 text-sm hover:bg-muted focus-visible:ring-[3px] focus-visible:ring-ring focus-visible:outline-hidden"
                >
                    <span class="min-w-0">
                        <span class="block break-words">
                            <bdi class="font-medium">{{ e.place }}</bdi> ·
                            {{ $t(e.text) }}: {{ $t(e.kind) }}
                            <bdi v-if="e.object">{{ e.object }}</bdi>
                        </span>
                        <bdi class="block text-muted-foreground">{{
                            e.actor ?? $t(e.by)
                        }}</bdi>
                    </span>
                    <bdi class="text-xs text-muted-foreground tabular-nums">{{
                        formatDateTime(e.at)
                    }}</bdi>
                </Link>
            </li>
        </ul>
    </section>
</template>
