<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { Head, router } from '@inertiajs/vue3';
import IssueController from '@/actions/Modules/Work/Http/IssueController';
import EmptyState from '@/components/EmptyState.vue';
import { Button } from '@/components/ui/button';
import { formatDateTime } from '@/i18n/formats';
import { t } from '@/i18n/strings';
import ProjectTabs from '../components/ProjectTabs.vue';
import type { Project } from '../types';

/** The tasks deleted in a project, each to be brought back (S-1794). */
const props = defineProps<{
    project: Project;
    tasks: {
        id: string;
        key: string;
        title: string;
        by: string | null;
        at: string | null;
    }[];
    page: number;
    pages: number;
    days: number;
}>();

defineOptions({
    layout: (page: { project: Project }) => ({
        breadcrumbs: [
            { title: t('work:title'), href: IssueController.index.url() },
            {
                title: t('work:deleted.title'),
                href: IssueController.deleted.url(page.project.id),
            },
        ],
    }),
});

function show(page: number): void {
    router.get(
        IssueController.deleted.url(props.project.id, { query: { page } }),
    );
}
</script>

<template>
    <Head :title="$t('work:deleted.title')" />

    <div class="space-y-6 px-4 py-6">
        <ProjectTabs :project="project" current="backlog" />
        <div>
            <h2 class="text-lg font-semibold">
                {{ $t('work:deleted.title') }}
            </h2>
            <p class="text-sm text-muted-foreground">
                {{ $t('work:deleted.help', { days }) }}
            </p>
        </div>
        <EmptyState
            v-if="tasks.length === 0"
            :title="$t('work:deleted.none')"
        />
        <ul v-else class="divide-y rounded-lg border">
            <li
                v-for="task in tasks"
                :key="task.id"
                class="flex flex-wrap items-center justify-between gap-3 px-4 py-3"
            >
                <div class="min-w-0">
                    <p class="break-words">
                        <bdi class="text-muted-foreground">{{ task.key }}</bdi>
                        <bdi class="ms-2 font-medium">{{ task.title }}</bdi>
                    </p>
                    <p class="text-sm text-muted-foreground">
                        {{
                            $t(
                                task.by ? 'work:deleted.by' : 'work:deleted.at',
                                {
                                    name: task.by ?? '',
                                    at: task.at ? formatDateTime(task.at) : '',
                                },
                            )
                        }}
                    </p>
                </div>
                <Button
                    variant="outline"
                    data-test="restore-task"
                    @click="router.post(IssueController.restore.url(task.id))"
                    >{{ $t('work:deleted.restore') }}</Button
                >
            </li>
        </ul>
        <div v-if="pages > 1" class="flex gap-2">
            <Button
                variant="outline"
                :disabled="page <= 1"
                @click="show(page - 1)"
                >{{ $t('core:pagination.previous') }}</Button
            >
            <Button
                variant="outline"
                :disabled="page >= pages"
                @click="show(page + 1)"
                >{{ $t('core:pagination.next') }}</Button
            >
        </div>
    </div>
</template>
