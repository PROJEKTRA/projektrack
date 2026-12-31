<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    Proprietary. Not part of the Community Edition.
-->
<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { Share2, SlidersHorizontal } from '@lucide/vue';
import DashboardTabs from '@/components/DashboardTabs.vue';
import EmptyState from '@/components/EmptyState.vue';
import { Button } from '@/components/ui/button';
import { t } from '@/i18n/strings';
import DashboardController from '@/actions/Modules/Controlling/Http/DashboardController';
import { dashboard as start } from '@/routes';
import ShareController from '@/actions/Modules/Controlling/Http/ShareController';
import SharedActions from '../components/SharedActions.vue';
import FigureCard from '../components/FigureCard.vue';
import type { Boards, ShownCard } from '../lib/cards';

defineProps<{
    dashboard: { id: string; name: string };
    /** Whose it is and where the person has it; null for an own one (S-1922). */
    shared: { owner: string; beside: boolean; first: boolean } | null;
    cards: ShownCard[];
    boards: Boards | null;
    mayChange: boolean;
    mayShare: boolean;
    /** Shared, and its owner has no right or no license to share any more. */
    mayEnd: boolean;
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

const end = (id: string) =>
    router.put(ShareController.update.url(id), {
        everybody: false,
        departments: [],
        people: [],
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
            <div>
                <h1 class="text-3xl font-normal tracking-tight">
                    <bdi>{{ dashboard.name }}</bdi>
                </h1>
                <p
                    v-if="shared"
                    class="text-sm text-muted-foreground"
                    data-test="owner"
                >
                    {{ $t('controlling:share.by', { name: shared.owner }) }}
                </p>
            </div>
            <SharedActions
                v-if="shared"
                :id="dashboard.id"
                :beside="shared.beside"
                :first="shared.first"
            />
            <div v-else class="flex flex-wrap gap-2">
                <Button
                    v-if="mayChange && mayShare"
                    as-child
                    variant="outline"
                    data-test="share"
                    ><Link :href="ShareController.edit(dashboard.id)"
                        ><Share2 aria-hidden="true" />{{
                            $t('controlling:share.title')
                        }}</Link
                    ></Button
                >
                <Button
                    v-if="mayEnd"
                    type="button"
                    variant="outline"
                    data-test="end-sharing"
                    @click="end(dashboard.id)"
                    >{{ $t('controlling:share.end') }}</Button
                >
                <Button as-child variant="outline" data-test="arrange"
                    ><Link :href="DashboardController.edit(dashboard.id)"
                        ><SlidersHorizontal aria-hidden="true" />{{
                            $t('controlling:cards.arrange')
                        }}</Link
                    ></Button
                >
            </div>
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
