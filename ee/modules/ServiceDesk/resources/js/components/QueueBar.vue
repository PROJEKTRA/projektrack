<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    Proprietary. Not part of the Community Edition.
-->
<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import DeskController from '@/actions/Modules/ServiceDesk/Http/DeskController';
import { Button } from '@/components/ui/button';
import type { Queue } from '../types';

/** The queues with how many requests of each the person sees (S-1897). */
defineProps<{ queues: Queue[]; current: string | null }>();
</script>

<template>
    <nav
        class="flex flex-wrap items-center gap-2"
        :aria-label="$t('servicedesk:queues.title')"
        data-test="queues"
    >
        <Button
            v-for="q in queues"
            :key="q.key"
            as-child
            size="sm"
            :variant="q.key === current ? 'secondary' : 'outline'"
            ><Link
                :href="DeskController.index.url({ query: { queue: q.key } })"
                :aria-current="q.key === current ? 'page' : undefined"
                :aria-label="
                    $t('servicedesk:queues.count', {
                        name: q.name,
                        count: q.count,
                    })
                "
                :data-test="`queue-${q.key}`"
                ><bdi>{{ q.name }}</bdi>
                <span class="text-muted-foreground tabular-nums">{{
                    q.count
                }}</span></Link
            ></Button
        >
        <slot />
    </nav>
</template>
