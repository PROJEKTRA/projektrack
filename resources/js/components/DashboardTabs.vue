<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { computed } from 'vue';
import ModuleTabs from '@/components/ModuleTabs.vue';
import { t } from '@/i18n/strings';
import { dashboard } from '@/routes';

/** The start page and the dashboards a person has beside it (S-2048). */
const props = defineProps<{
    boards: {
        boards: { name: string; href: string }[];
        /** Where those other people share are offered (S-1922). */
        shared: string | null;
    };
    /** The address of the open one; left out on the start page. */
    current?: string;
}>();

const items = computed(() => [
    {
        key: 'start',
        text: t('core:dashboard.start'),
        href: dashboard({ query: { start: 1 } }),
        test: 'board-start',
    },
    ...props.boards.boards.map((board) => ({
        key: board.href,
        text: board.name,
        href: board.href,
        test: 'board',
    })),
    ...(props.boards.shared
        ? [
              {
                  key: props.boards.shared,
                  text: t('core:dashboard.shared'),
                  href: props.boards.shared,
                  test: 'boards-shared',
              },
          ]
        : []),
]);
</script>

<template>
    <ModuleTabs
        :items="items"
        :current="current ?? 'start'"
        :label="$t('core:dashboard.boards')"
    />
</template>
