<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    Proprietary. Not part of the Community Edition.
-->
<script setup lang="ts">
import { Link, router } from '@inertiajs/vue3';
import DeskController from '@/actions/Modules/ServiceDesk/Http/DeskController';
import { Button } from '@/components/ui/button';
import { useShortcuts } from '@/lib/shortcuts';
import type { QueuePlace } from '../types';

/** The way through a queue from one request to the next, without going back to the list (S-1897). */
const props = defineProps<{ queue: QueuePlace }>();

const to = (id: string) =>
    DeskController.show.url(id, { query: { queue: props.queue.key } });
const go = (id: string | null) => id && router.visit(to(id));

useShortcuts({
    j: {
        text: 'servicedesk:keys.next',
        on: () => props.queue.next !== null,
        run: () => go(props.queue.next),
    },
    k: {
        text: 'servicedesk:keys.previous',
        on: () => props.queue.previous !== null,
        run: () => go(props.queue.previous),
    },
});
</script>

<template>
    <nav
        class="flex flex-wrap items-center gap-2 text-sm"
        :aria-label="queue.name"
        data-test="queue-nav"
    >
        <Link
            class="text-link underline-offset-4 hover:underline"
            :href="DeskController.index.url({ query: { queue: queue.key } })"
            data-test="to-queue"
            >{{ $t('servicedesk:queues.back', { queue: queue.name }) }}</Link
        >
        <span class="ms-auto text-muted-foreground" data-test="queue-position">
            {{
                queue.position === null
                    ? $t('servicedesk:queues.left')
                    : $t('servicedesk:queues.position', {
                          position: queue.position,
                          total: queue.total,
                      })
            }}
        </span>
        <Button
            v-for="[way, id] in [
                ['previous', queue.previous],
                ['next', queue.next],
            ] as const"
            :key="way"
            :as-child="id !== null"
            size="sm"
            variant="outline"
            :disabled="id === null"
            :data-test="`queue-${way}`"
            ><Link v-if="id" :href="to(id)">{{
                $t(`servicedesk:queues.${way}`)
            }}</Link>
            <template v-else>{{
                $t(`servicedesk:queues.${way}`)
            }}</template></Button
        >
    </nav>
</template>
