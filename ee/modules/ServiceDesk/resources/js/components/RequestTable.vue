<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    Proprietary. Not part of the Community Edition.
-->
<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import DeskController from '@/actions/Modules/ServiceDesk/Http/DeskController';
import IssueController from '@/actions/Modules/Work/Http/IssueController';
import { formatDateTime } from '@/i18n/formats';
import type { RequestRow } from '../types';
import PublicBadge from './PublicBadge.vue';

defineProps<{ rows: RequestRow[]; caption: string }>();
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
                            'status',
                            'task',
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
                <tr v-for="r in rows" :key="r.id" class="border-t align-top">
                    <td class="px-3 py-2 whitespace-nowrap">
                        <bdi>{{ r.number }}</bdi>
                    </td>
                    <td class="px-3 py-2">
                        <Link
                            class="break-words text-link underline-offset-4 hover:underline"
                            :href="
                                r.task
                                    ? IssueController.show.url(r.task.id)
                                    : DeskController.show.url(r.id)
                            "
                            ><bdi>{{ r.subject }}</bdi></Link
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
                        <PublicBadge :status="r.public_status" />
                    </td>
                    <td class="px-3 py-2">
                        <template v-if="r.task">
                            <bdi class="whitespace-nowrap">{{
                                r.task.key
                            }}</bdi>
                            <span class="block text-muted-foreground"
                                ><bdi>{{
                                    r.task.assignee ??
                                    $t('servicedesk:unassigned')
                                }}</bdi></span
                            >
                        </template>
                        <template v-else>{{
                            $t('servicedesk:unplaced')
                        }}</template>
                    </td>
                    <td class="px-3 py-2 whitespace-nowrap">
                        <bdi>{{ formatDateTime(r.arrived_at) }}</bdi>
                    </td>
                </tr>
            </tbody>
        </table>
    </div>
</template>
