<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    Proprietary. Not part of the Community Edition.
-->
<script setup lang="ts">
import { Head, Link, usePage } from '@inertiajs/vue3';
import { Package } from '@lucide/vue';
import { ref } from 'vue';
import ProductController from '@/actions/Modules/Product/Http/ProductController';
import RoadmapController from '@/actions/Modules/Product/Http/RoadmapController';
import EmptyState from '@/components/EmptyState.vue';
import Heading from '@/components/Heading.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { t } from '@/i18n/strings';
import ProductDialog from '../components/ProductDialog.vue';
import type { Named, Product } from '../types';
import { COLORS } from '../types';

defineProps<{
    products: Product[];
    may: { manage: boolean };
    projects?: Named[];
    people?: Named[];
    colors?: string[];
    measures?: string[];
    needs?: string[];
}>();

defineOptions({
    layout: () => ({
        breadcrumbs: [
            { title: t('product:title'), href: ProductController.index() },
        ],
    }),
});

const page = usePage();
const creating = ref(false);
</script>

<template>
    <Head :title="$t('product:title')" />

    <div class="space-y-6 px-4 py-6">
        <div class="flex flex-wrap items-start justify-between gap-4">
            <Heading
                class="mb-0"
                :title="$t('product:title')"
                about="product"
                :description="$t('product:description')"
            />
            <Button v-if="products.length > 1" variant="secondary" as-child>
                <Link :href="RoadmapController.index()">{{
                    $t('product:roadmap.of_all')
                }}</Link>
            </Button>
            <Button
                v-if="may.manage && products.length"
                data-test="create-product"
                @click="creating = true"
                >{{ $t('product:create') }}</Button
            >
        </div>

        <EmptyState
            v-if="products.length === 0"
            :title="$t('product:empty')"
            :description="$t('product:empty_hint')"
            :icon="Package"
        >
            <Button
                v-if="may.manage"
                data-test="create-product"
                @click="creating = true"
                >{{ $t('product:create') }}</Button
            >
        </EmptyState>

        <ul v-else class="grid gap-4 md:grid-cols-2 xl:grid-cols-3">
            <li
                v-for="p in products"
                :key="p.id"
                class="relative flex flex-col gap-3 rounded-card border bg-card p-5 focus-within:ring-2 focus-within:ring-ring hover:border-primary/40"
                :data-test="`product-${p.key}`"
            >
                <div class="flex items-center gap-2">
                    <span
                        class="size-3 shrink-0 rounded-full"
                        :class="COLORS[p.color]"
                        aria-hidden="true"
                    ></span>
                    <Link
                        :href="ProductController.overview.url(p.id)"
                        class="min-w-0 flex-1 truncate text-base font-medium outline-hidden after:absolute after:inset-0"
                        ><bdi>{{ p.name }}</bdi></Link
                    >
                    <bdi class="text-xs text-muted-foreground">{{ p.key }}</bdi>
                    <Badge v-if="p.state === 'closed'" variant="secondary">{{
                        $t('product:state.closed')
                    }}</Badge>
                </div>
                <p
                    v-if="p.description"
                    class="line-clamp-2 text-sm text-muted-foreground"
                    dir="auto"
                >
                    {{ p.description }}
                </p>
                <p class="mt-auto text-sm text-muted-foreground">
                    <template v-if="p.projects.length"
                        ><bdi>{{
                            p.projects.map((x) => x.name).join(', ')
                        }}</bdi></template
                    >
                    <template v-else>{{ $t('product:no_projects') }}</template>
                    <template v-if="p.responsible">
                        · <bdi>{{ p.responsible.name }}</bdi></template
                    >
                </p>
            </li>
        </ul>
    </div>

    <ProductDialog
        v-if="may.manage"
        v-model:open="creating"
        :product="null"
        :projects="projects ?? []"
        :people="people ?? []"
        :colors="colors ?? []"
        :measures="measures ?? []"
        :needs="needs ?? []"
        :share="false"
        :self="page.props.auth.user?.id ?? ''"
    />
</template>
