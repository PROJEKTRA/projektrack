<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    Proprietary. Not part of the Community Edition.
-->
<script setup lang="ts">
import { Link, router } from '@inertiajs/vue3';
import { computed } from 'vue';
import { toast } from 'vue-sonner';
import DeskController from '@/actions/Modules/ServiceDesk/Http/DeskController';
import { Button } from '@/components/ui/button';
import { formatDateTime } from '@/i18n/formats';
import { useShortcuts } from '@/lib/shortcuts';
import type { RequestRow } from '../types';
import ClockState from './ClockState.vue';
import PublicBadge from './PublicBadge.vue';

const props = defineProps<{
    rows: RequestRow[];
    caption: string;
    /** The queue or the filters the way goes on through. */
    address: Record<string, string>;
    /** Whether the person works on requests. */
    take: boolean;
}>();

/** Without targets there is no column for them. */
const timed = computed(() => props.rows.some((r) => r.clock !== null));

const free = (r: RequestRow | undefined): boolean =>
    props.take && !!r?.task && r.task.assignee === null;

/** The row the focus is in; -1 for none. */
const at = (): number =>
    links().findIndex((a) => a.closest('tr')?.contains(document.activeElement));
const links = (): HTMLElement[] => [
    ...document.querySelectorAll<HTMLElement>('[data-row-link]'),
];

function walk(step: 1 | -1): void {
    const all = links();
    const now = at();
    const next =
        now === -1 ? 0 : Math.min(Math.max(now + step, 0), all.length - 1);
    all[next]?.focus();
}

function mine(r: RequestRow): void {
    router.post(
        DeskController.take.url(r.id),
        {},
        {
            preserveScroll: true,
            onError: (e) => void toast.error(Object.values(e)[0] ?? ''),
        },
    );
}

useShortcuts({
    j: { text: 'servicedesk:keys.next', run: () => walk(1) },
    k: { text: 'servicedesk:keys.previous', run: () => walk(-1) },
    t: {
        text: 'servicedesk:keys.take',
        on: () => props.take,
        run: () => {
            const r = props.rows[at()];

            if (r && free(r)) {
                mine(r);
            }
        },
    },
});
</script>

<template>
    <div class="relative overflow-x-auto rounded-lg border">
        <table class="w-full text-sm">
            <caption class="sr-only">
                {{
                    caption
                }}
            </caption>
            <thead class="bg-muted/50 text-muted-foreground">
                <tr>
                    <th
                        v-for="c in [
                            'number',
                            'subject',
                            'company',
                            'priority',
                            'status',
                            'assignee',
                            ...(timed ? ['due'] : []),
                            'arrived',
                        ]"
                        :key="c"
                        scope="col"
                        class="px-3 py-2 text-start font-medium"
                    >
                        {{ $t(`servicedesk:field.${c}`) }}
                    </th>
                </tr>
            </thead>
            <tbody>
                <tr
                    v-for="r in rows"
                    :key="r.id"
                    class="border-t align-top focus-within:bg-muted/50"
                    data-test="request-row"
                >
                    <td class="px-3 py-2 whitespace-nowrap">
                        <bdi>{{ r.number }}</bdi>
                    </td>
                    <td class="px-3 py-2">
                        <Link
                            class="break-words text-link underline-offset-4 hover:underline"
                            data-row-link
                            :href="
                                DeskController.show.url(r.id, {
                                    query: address,
                                })
                            "
                            ><bdi>{{ r.subject }}</bdi></Link
                        >
                        <Badge
                            v-if="r.sample"
                            class="ms-2"
                            variant="outline"
                            data-test="sample"
                            >{{ $t('servicedesk:sample.mark') }}</Badge
                        >
                        <span v-if="r.type" class="block text-muted-foreground"
                            ><bdi>{{ r.type }}</bdi></span
                        >
                    </td>
                    <td class="px-3 py-2">
                        <bdi>{{ r.company }}</bdi>
                        <span class="block text-muted-foreground"
                            ><bdi>{{ r.requester }}</bdi></span
                        >
                    </td>
                    <td class="px-3 py-2">
                        {{ $t(`work:priority.${r.priority}`) }}
                    </td>
                    <td class="px-3 py-2">
                        <PublicBadge :status="r.public_status" />
                    </td>
                    <td class="px-3 py-2">
                        <template v-if="!r.task">{{
                            $t('servicedesk:unplaced')
                        }}</template>
                        <Button
                            v-else-if="free(r)"
                            size="sm"
                            variant="outline"
                            :aria-label="`${$t('servicedesk:take')}: ${r.number} ${r.subject}`"
                            data-test="take"
                            @click="mine(r)"
                            >{{ $t('servicedesk:take') }}</Button
                        >
                        <bdi v-else>{{
                            r.task.assignee ?? $t('servicedesk:unassigned')
                        }}</bdi>
                    </td>
                    <td v-if="timed" class="px-3 py-2" data-test="due">
                        <template v-if="r.clock">
                            {{ $t(`servicedesk:clock.${r.clock.kind}`) }}
                            <span class="block"
                                ><ClockState :clock="r.clock"
                            /></span>
                        </template>
                    </td>
                    <td class="px-3 py-2 whitespace-nowrap">
                        <bdi>{{ formatDateTime(r.arrived_at) }}</bdi>
                        <span
                            class="block text-muted-foreground"
                            data-test="channel"
                            >{{ $t(`servicedesk:channel.${r.channel}`) }}</span
                        >
                    </td>
                </tr>
            </tbody>
        </table>
    </div>
</template>
