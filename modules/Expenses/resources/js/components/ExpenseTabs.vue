<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { computed } from 'vue';
import ExpenseController from '@/actions/Modules/Expenses/Http/ExpenseController';
import ExpenseRateController from '@/actions/Modules/Expenses/Http/ExpenseRateController';
import { Button } from '@/components/ui/button';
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
    <nav
        v-if="items.length > 1"
        class="flex flex-wrap gap-2"
        :aria-label="$t('expenses:title')"
    >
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
                >{{ $t(`expenses:tab.${item.key}`) }}</Link
            ></Button
        >
    </nav>
</template>
