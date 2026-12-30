<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    Proprietary. Not part of the Community Edition.
-->
<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { SlidersHorizontal } from '@lucide/vue';
import DashboardTabs from '@/components/DashboardTabs.vue';
import EmptyState from '@/components/EmptyState.vue';
import { Button } from '@/components/ui/button';
import { t } from '@/i18n/strings';
import DashboardController from '@/actions/Modules/Controlling/Http/DashboardController';
import { dashboard as start } from '@/routes';
import FigureCard from '../components/FigureCard.vue';
import type { Boards, ShownCard } from '../lib/cards';

defineProps<{
    dashboard: { id: string; name: string };
    cards: ShownCard[];
    boards: Boards | null;
    mayChange: boolean;
}>();

defineOptions({
    layout: (page: { dashboard: { id: string; name: string } }) => ({
        breadcrumbs: [
            {
                title: t('core:nav.dashboard'),
                href: start({ query: { start: 1 } }),
            },
            {
                title: page.dashboard.name,
                href: DashboardController.show(page.dashboard.id),
            },
        ],
    }),
});

const SPANS: Record<string, string> = {
    small: '',
    medium: 'sm:col-span-2',
    large: 'sm:col-span-2 xl:col-span-4',
};
</script>

<template>
    <Head :title="dashboard.name" />

    <div class="space-y-6 px-4 py-6">
        <div class="flex flex-wrap items-start justify-between gap-4">
            <h1 class="text-3xl font-normal tracking-tight">
                <bdi>{{ dashboard.name }}</bdi>
            </h1>
            <Button
                v-if="mayChange"
                as-child
                variant="outline"
                data-test="arrange"
                ><Link :href="DashboardController.edit(dashboard.id)"
                    ><SlidersHorizontal aria-hidden="true" />{{
                        $t('controlling:cards.arrange')
                    }}</Link
                ></Button
            >
        </div>
        <DashboardTabs
            v-if="boards"
            :boards="boards"
            :current="DashboardController.show(dashboard.id).url"
        />
        <EmptyState
            v-if="cards.length === 0"
            :title="$t('controlling:cards.empty')"
            :description="$t('controlling:cards.empty_help')"
        />
        <ul v-else class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
            <li v-for="card in cards" :key="card.id" :class="SPANS[card.size]">
                <FigureCard :card="card" />
            </li>
        </ul>
    </div>
</template>
