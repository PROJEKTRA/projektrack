<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { History as HistoryIcon } from '@lucide/vue';
import HistoryController from '@/actions/Modules/Projects/Http/HistoryController';
import ProjectController from '@/actions/Modules/Projects/Http/ProjectController';
import EmptyState from '@/components/EmptyState.vue';
import Heading from '@/components/Heading.vue';
import { Button } from '@/components/ui/button';
import { formatDateTime } from '@/i18n/formats';
import { t } from '@/i18n/strings';
import { actionLabel, fieldLabel } from '../history';
import type { HistoryEntry } from '../history';

defineProps<{
    project: { id: string; name: string; number: string };
    history: {
        data: HistoryEntry[];
        prev_page_url: string | null;
        next_page_url: string | null;
    };
}>();

defineOptions({
    layout: (page: { project: { id: string; name: string } }) => ({
        breadcrumbs: [
            { title: t('projects:title'), href: ProjectController.index() },
            {
                title: page.project.name,
                href: ProjectController.show(page.project.id),
            },
            {
                title: t('projects:history.title'),
                href: HistoryController.show(page.project.id),
            },
        ],
    }),
});

function actorName(entry: HistoryEntry): string {
    if (entry.actor.type === 'system') {
        return t('core:audit.actor.system');
    }

    if (entry.actor.type === 'guest') {
        return t('core:audit.actor.guest');
    }

    return entry.actor.name ?? t('core:audit.actor.unknown');
}
</script>

<template>
    <Head :title="`${project.name}: ${$t('projects:history.title')}`" />

    <div class="space-y-6 px-4 py-6">
        <Heading
            :title="$t('projects:history.title')"
            :description="$t('projects:history.description')"
        />

        <EmptyState
            v-if="history.data.length === 0"
            :icon="HistoryIcon"
            :title="$t('projects:history.empty')"
        />
        <div v-else class="relative overflow-x-auto rounded-lg border">
            <table class="w-full text-sm" data-test="history-entries">
                <thead class="bg-muted/50 text-muted-foreground">
                    <tr>
                        <th
                            scope="col"
                            class="px-4 py-2 text-start font-medium"
                        >
                            {{ $t('core:audit.column.time') }}
                        </th>
                        <th
                            scope="col"
                            class="px-4 py-2 text-start font-medium"
                        >
                            {{ $t('core:audit.column.actor') }}
                        </th>
                        <th
                            scope="col"
                            class="px-4 py-2 text-start font-medium"
                        >
                            {{ $t('core:audit.column.action') }}
                        </th>
                        <th
                            scope="col"
                            class="px-4 py-2 text-start font-medium"
                        >
                            {{ $t('core:audit.column.object') }}
                        </th>
                        <th
                            scope="col"
                            class="px-4 py-2 text-start font-medium"
                        >
                            {{ $t('projects:history.fields') }}
                        </th>
                    </tr>
                </thead>
                <tbody>
                    <tr
                        v-for="e in history.data"
                        :key="e.seq"
                        class="border-t align-top"
                    >
                        <td class="px-4 py-2 whitespace-nowrap tabular-nums">
                            <bdi>{{ formatDateTime(e.occurred_at) }}</bdi>
                        </td>
                        <td class="px-4 py-2">
                            <bdi
                                :class="
                                    e.actor.type === 'user'
                                        ? ''
                                        : 'text-muted-foreground'
                                "
                                >{{ actorName(e) }}</bdi
                            >
                        </td>
                        <td class="px-4 py-2">
                            {{ actionLabel(e.action) }}
                        </td>
                        <td class="px-4 py-2">
                            <span class="text-muted-foreground"
                                >{{
                                    $t(
                                        `projects:history.object.${e.object.type}`,
                                    )
                                }}
                            </span>
                            <bdi v-if="e.object.label">{{
                                e.object.label
                            }}</bdi>
                        </td>
                        <td class="px-4 py-2">
                            <ul class="flex flex-wrap gap-x-3 gap-y-1">
                                <li
                                    v-for="(f, i) in e.fields"
                                    :key="i"
                                    :class="
                                        f === null
                                            ? 'text-muted-foreground italic'
                                            : ''
                                    "
                                >
                                    {{
                                        f === null
                                            ? $t('projects:history.restricted')
                                            : e.action === 'fields_changed'
                                              ? f
                                              : fieldLabel(f)
                                    }}
                                </li>
                            </ul>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

        <div
            v-if="history.prev_page_url || history.next_page_url"
            class="flex gap-2"
        >
            <Button v-if="history.prev_page_url" as-child variant="secondary"
                ><Link :href="history.prev_page_url">{{
                    $t('projects:previous')
                }}</Link></Button
            >
            <Button v-if="history.next_page_url" as-child variant="secondary"
                ><Link :href="history.next_page_url">{{
                    $t('projects:next')
                }}</Link></Button
            >
        </div>
    </div>
</template>
