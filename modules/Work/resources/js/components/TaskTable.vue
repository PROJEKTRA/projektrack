<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import IssueController from '@/actions/Modules/Work/Http/IssueController';
import { Badge } from '@/components/ui/badge';
import { formatDay } from '@/i18n/formats';
import type { Row } from '../types';

defineProps<{ rows: Row[]; project?: boolean }>();
</script>

<template>
    <div class="overflow-x-auto rounded-lg border">
        <table class="w-full text-sm">
            <thead>
                <tr class="border-b text-muted-foreground">
                    <th scope="col" class="p-3 text-start font-medium">
                        {{ $t('work:field.key') }}
                    </th>
                    <th scope="col" class="p-3 text-start font-medium">
                        {{ $t('work:field.title') }}
                    </th>
                    <th
                        v-if="project"
                        scope="col"
                        class="p-3 text-start font-medium"
                    >
                        {{ $t('work:field.project') }}
                    </th>
                    <th scope="col" class="p-3 text-start font-medium">
                        {{ $t('work:field.status') }}
                    </th>
                    <th scope="col" class="p-3 text-start font-medium">
                        {{ $t('work:field.priority') }}
                    </th>
                    <th scope="col" class="p-3 text-start font-medium">
                        {{ $t('work:field.assignee') }}
                    </th>
                    <th scope="col" class="p-3 text-start font-medium">
                        {{ $t('work:field.due_date') }}
                    </th>
                </tr>
            </thead>
            <tbody>
                <tr
                    v-for="r in rows"
                    :key="r.id"
                    class="border-b last:border-b-0"
                    data-test="task-row"
                >
                    <td class="p-3 whitespace-nowrap text-muted-foreground">
                        <bdi>{{ r.key }}</bdi>
                    </td>
                    <td class="p-3">
                        <Link
                            class="font-medium text-primary underline-offset-4 hover:underline"
                            :href="IssueController.show.url(r.id)"
                            ><bdi>{{ r.title }}</bdi></Link
                        >
                        <span class="mt-1 flex flex-wrap gap-1">
                            <Badge variant="outline"
                                ><bdi>{{ r.type }}</bdi></Badge
                            >
                            <Badge
                                v-for="l in r.labels"
                                :key="l"
                                variant="secondary"
                                ><bdi>{{ l }}</bdi></Badge
                            >
                        </span>
                    </td>
                    <td v-if="project" class="p-3">
                        <bdi>{{ r.project }}</bdi>
                    </td>
                    <td class="p-3">
                        <bdi>{{ r.status_name }}</bdi>
                    </td>
                    <td class="p-3">
                        {{ $t(`work:priority.${r.priority}`) }}
                    </td>
                    <td class="p-3">
                        <bdi>{{ r.assignee?.name }}</bdi>
                    </td>
                    <td class="p-3 whitespace-nowrap">
                        <bdi v-if="r.due_date">{{ formatDay(r.due_date) }}</bdi>
                    </td>
                </tr>
            </tbody>
        </table>
    </div>
</template>
