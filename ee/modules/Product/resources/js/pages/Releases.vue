<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    Proprietary. Not part of the Community Edition.
-->
<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { Rocket } from '@lucide/vue';
import { computed, ref } from 'vue';
import ProductController from '@/actions/Modules/Product/Http/ProductController';
import ReleaseController from '@/actions/Modules/Product/Http/ReleaseController';
import EmptyState from '@/components/EmptyState.vue';
import { Button } from '@/components/ui/button';
import { formatDay } from '@/i18n/formats';
import { t } from '@/i18n/strings';
import ProductHead from '../components/ProductHead.vue';
import ProgressBar from '../components/ProgressBar.vue';
import ReleaseDialog from '../components/ReleaseDialog.vue';
import StateBadge from '../components/StateBadge.vue';
import type { Heading, Release } from '../types';

const props = defineProps<{
    product: Heading;
    releases: Release[];
    may: { manage: boolean };
}>();

defineOptions({
    layout: (page: { product: Heading }) => ({
        breadcrumbs: [
            { title: t('product:title'), href: ProductController.index() },
            {
                title: page.product.name,
                href: ProductController.overview(page.product.id),
            },
            {
                title: t('product:release.title'),
                href: ReleaseController.index(page.product.id),
            },
        ],
    }),
});

const creating = ref(false);
const groups = computed(() =>
    [
        {
            key: 'open',
            title: null,
            releases: props.releases.filter((r) =>
                ['planned', 'in_progress'].includes(r.state),
            ),
        },
        {
            key: 'over',
            title: t('product:release.over'),
            releases: props.releases.filter(
                (r) => !['planned', 'in_progress'].includes(r.state),
            ),
        },
    ].filter((g) => g.releases.length > 0),
);
const editable = computed(
    () => props.may.manage && props.product.state === 'active',
);
</script>

<template>
    <Head :title="`${$t('product:release.title')}: ${product.name}`" />

    <div class="space-y-6 px-4 py-6">
        <ProductHead :product="product" current="releases">
            <Button
                v-if="editable && releases.length"
                data-test="create-release"
                @click="creating = true"
                >{{ $t('product:release.create') }}</Button
            >
        </ProductHead>

        <EmptyState
            v-if="releases.length === 0"
            :title="$t('product:release.empty')"
            :description="$t('product:release.empty_hint')"
            :icon="Rocket"
        >
            <Button
                v-if="editable"
                data-test="create-release"
                @click="creating = true"
                >{{ $t('product:release.create') }}</Button
            >
        </EmptyState>

        <section v-for="g in groups" :key="g.key" class="space-y-3">
            <h2 v-if="g.title" class="text-lg">{{ g.title }}</h2>
            <ul class="divide-y rounded-card border bg-card">
                <li
                    v-for="r in g.releases"
                    :key="r.id"
                    class="relative grid gap-3 px-5 py-4 focus-within:ring-2 focus-within:ring-ring hover:bg-muted/40 md:grid-cols-[minmax(0,1fr)_16rem] md:items-center"
                    :data-test="`release-${r.version ?? r.name}`"
                >
                    <div class="min-w-0 space-y-1">
                        <div class="flex flex-wrap items-center gap-2">
                            <Link
                                :href="
                                    ReleaseController.release.url([
                                        product.id,
                                        r.id,
                                    ])
                                "
                                class="font-medium outline-hidden after:absolute after:inset-0"
                                ><bdi>{{ r.label }}</bdi></Link
                            >
                            <StateBadge kind="release" :state="r.state" />
                        </div>
                        <p
                            v-if="r.released_on ?? r.planned_on"
                            class="text-sm text-muted-foreground"
                        >
                            <bdi v-if="r.released_on">{{
                                formatDay(r.released_on)
                            }}</bdi>
                            <template v-else-if="r.planned_on">{{
                                $t('product:release.planned_for', {
                                    day: formatDay(r.planned_on),
                                })
                            }}</template>
                        </p>
                    </div>
                    <ProgressBar :progress="r.progress" />
                </li>
            </ul>
        </section>
    </div>

    <ReleaseDialog
        v-if="editable"
        v-model:open="creating"
        :product-id="product.id"
        :release="null"
    />
</template>
