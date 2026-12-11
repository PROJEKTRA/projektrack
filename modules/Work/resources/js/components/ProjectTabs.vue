<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { computed } from 'vue';
import BoardController from '@/actions/Modules/Work/Http/BoardController';
import IssueController from '@/actions/Modules/Work/Http/IssueController';
import SettingsController from '@/actions/Modules/Work/Http/SettingsController';
import { Button } from '@/components/ui/button';
import type { Project } from '../types';

const props = defineProps<{
    project: Project;
    current: 'list' | 'board' | 'backlog' | 'reports' | 'settings';
}>();

const items = computed(() => [
    {
        key: 'list',
        href: IssueController.index.url({
            query: { project: props.project.id, state: 'open' },
        }),
    },
    { key: 'board', href: BoardController.board.url(props.project.id) },
    { key: 'backlog', href: BoardController.backlog.url(props.project.id) },
    { key: 'reports', href: BoardController.reports.url(props.project.id) },
    ...(props.project.manage
        ? [
              {
                  key: 'settings',
                  href: SettingsController.project.url(props.project.id),
              },
          ]
        : []),
]);
</script>

<template>
    <nav class="flex flex-wrap gap-2" :aria-label="project.name">
        <Button
            v-for="item in items"
            :key="item.key"
            as-child
            size="sm"
            :variant="item.key === current ? 'secondary' : 'ghost'"
            ><Link
                :href="item.href"
                :aria-current="item.key === current ? 'page' : undefined"
                :data-test="`tab-${item.key}`"
                >{{ $t(`work:tab.${item.key}`) }}</Link
            ></Button
        >
    </nav>
</template>
