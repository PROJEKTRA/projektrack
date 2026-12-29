<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    Proprietary. Not part of the Community Edition.
-->
<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import DeskController from '@/actions/Modules/ServiceDesk/Http/DeskController';
import Heading from '@/components/Heading.vue';
import { Button } from '@/components/ui/button';
import { t } from '@/i18n/strings';
import DeskTabs from '../components/DeskTabs.vue';
import RequestTable from '../components/RequestTable.vue';
import type { RequestRow } from '../types';

defineProps<{
    /** Null for who may not place them. */
    unplaced: RequestRow[] | null;
    show: 'open' | 'solved';
    requests: {
        rows: RequestRow[];
        page: number;
        pages: number;
        total: number;
    };
    may: { settings: boolean; types: boolean };
}>();

defineOptions({
    layout: () => ({
        breadcrumbs: [
            {
                title: t('servicedesk:module_name'),
                href: DeskController.index(),
            },
        ],
    }),
});

const to = (show: string, page: number) =>
    DeskController.index.url({ query: { show, page } });
</script>

<template>
    <Head :title="$t('servicedesk:module_name')" />

    <div class="space-y-6 px-4 py-6">
        <Heading
            :title="$t('servicedesk:module_name')"
            :description="$t('servicedesk:description')"
        />
        <DeskTabs
            current="requests"
            requests
            :kinds="may.types"
            :settings="may.settings"
        />

        <section
            v-if="unplaced && unplaced.length > 0"
            class="space-y-3"
            data-test="unplaced"
        >
            <h2 class="font-medium">{{ $t('servicedesk:unplaced') }}</h2>
            <p class="text-sm text-muted-foreground">
                {{ $t('servicedesk:unplaced_hint') }}
            </p>
            <RequestTable
                :rows="unplaced"
                :caption="$t('servicedesk:unplaced')"
            />
        </section>

        <section class="space-y-3">
            <div class="flex flex-wrap items-center gap-2">
                <Button
                    v-for="s in ['open', 'solved']"
                    :key="s"
                    as-child
                    size="sm"
                    :variant="s === show ? 'secondary' : 'outline'"
                    ><Link
                        :href="to(s, 1)"
                        :aria-current="s === show ? 'true' : undefined"
                        >{{ $t(`servicedesk:show.${s}`) }}</Link
                    ></Button
                >
            </div>
            <p v-if="requests.rows.length === 0" class="text-muted-foreground">
                {{ $t(`servicedesk:empty.${show}`) }}
            </p>
            <RequestTable
                v-else
                :rows="requests.rows"
                :caption="$t(`servicedesk:show.${show}`)"
            />
            <nav
                v-if="requests.pages > 1"
                class="flex items-center gap-2 text-sm"
                :aria-label="$t('servicedesk:portal.pages')"
            >
                <Button
                    v-if="requests.page > 1"
                    as-child
                    size="sm"
                    variant="outline"
                    ><Link :href="to(show, requests.page - 1)">{{
                        $t('servicedesk:portal.back')
                    }}</Link></Button
                >
                <span>{{ requests.page }} / {{ requests.pages }}</span>
                <Button
                    v-if="requests.page < requests.pages"
                    as-child
                    size="sm"
                    variant="outline"
                    ><Link :href="to(show, requests.page + 1)">{{
                        $t('servicedesk:portal.next')
                    }}</Link></Button
                >
            </nav>
        </section>
    </div>
</template>
