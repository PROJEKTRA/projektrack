<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { computed } from 'vue';
import ExpenseController from '@/actions/Modules/Expenses/Http/ExpenseController';
import ExpenseRateController from '@/actions/Modules/Expenses/Http/ExpenseRateController';
import ModuleTabs from '@/components/ModuleTabs.vue';
import type { Tabs } from '../types';

const props = defineProps<{
    tabs: Tabs;
    current: 'own' | 'approvals' | 'rates';
}>();

// Pages the user may open; the server checks every one again.
const items = computed(() =>
    [
        { key: 'own', show: props.tabs.own, href: ExpenseController.index() },
        {
            key: 'approvals',
            show: props.tabs.approve,
            href: ExpenseController.approvals(),
        },
        {
            key: 'rates',
            show: props.tabs.manage,
            href: ExpenseRateController.index(),
        },
    ].filter((item) => item.show),
);
</script>

<template>
    <ModuleTabs
        :items="
            items.map((item) => ({
                ...item,
                text: $t(`expenses:tab.${item.key}`),
                show: true,
            }))
        "
        :current="current"
        :label="$t('expenses:title')"
    />
</template>
