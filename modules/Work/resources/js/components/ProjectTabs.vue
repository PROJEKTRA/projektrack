<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { computed } from 'vue';
import BoardController from '@/actions/Modules/Work/Http/BoardController';
import IssueController from '@/actions/Modules/Work/Http/IssueController';
import SettingsController from '@/actions/Modules/Work/Http/SettingsController';
import ModuleTabs from '@/components/ModuleTabs.vue';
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
    <ModuleTabs
        :items="
            items.map((item) => ({
                ...item,
                text: $t(`work:tab.${item.key}`),
                show: true,
            }))
        "
        :current="current"
        :label="project.name"
    />
</template>
