<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    Proprietary. Not part of the Community Edition.
-->
<script setup lang="ts">
import { Head, router } from '@inertiajs/vue3';
import { Layers } from '@lucide/vue';
import { computed, ref } from 'vue';
import InitiativeController from '@/actions/Modules/Product/Http/InitiativeController';
import ProductController from '@/actions/Modules/Product/Http/ProductController';
import AboutThing from '@/components/AboutThing.vue';
import EmptyState from '@/components/EmptyState.vue';
import { Button } from '@/components/ui/button';
import { formatDateTime } from '@/i18n/formats';
import { t } from '@/i18n/strings';
import InitiativeDialog from '../components/InitiativeDialog.vue';
import InitiativeRow from '../components/InitiativeRow.vue';
import ProductHead from '../components/ProductHead.vue';
import type { Heading, Initiative, Named } from '../types';

const props = defineProps<{
    product: Heading;
    initiatives: Initiative[];
    deleted: {
        id: string;
        title: string;
        outside: boolean;
        deleted_at: string;
    }[];
    may: { manage: boolean; share: boolean };
    people?: Named[];
    goals?: Named[];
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
                title: t('product:initiative.title'),
                href: InitiativeController.index(page.product.id),
            },
        ],
    }),
});

const creating = ref(false);
const editable = computed(
    () => props.may.manage && props.product.state === 'active',
);

function restore(id: string): void {
    router.delete(InitiativeController.restore.url([props.product.id, id]), {
        preserveScroll: true,
    });
}
</script>

<template>
    <Head :title="`${$t('product:initiative.title')}: ${product.name}`" />

    <div class="space-y-6 px-4 py-6">
        <ProductHead :product="product" current="initiatives">
            <AboutThing
                v-if="initiatives.length"
                thing="initiative"
                class="self-center"
            />
            <Button
                v-if="editable && initiatives.length"
                data-test="create-initiative"
                @click="creating = true"
                >{{ $t('product:initiative.create') }}</Button
            >
        </ProductHead>

        <EmptyState
            v-if="initiatives.length === 0"
            :title="$t('product:initiative.empty')"
            :icon="Layers"
        >
            <ul class="max-w-xl space-y-2 text-start text-sm">
                <li>{{ $t('product:explain.goal') }}</li>
                <li>{{ $t('product:explain.initiative') }}</li>
                <li>{{ $t('product:explain.epic') }}</li>
            </ul>
            <Button
                v-if="editable"
                data-test="create-initiative"
                @click="creating = true"
                >{{ $t('product:initiative.create') }}</Button
            >
        </EmptyState>
        <ul v-else class="divide-y rounded-card border bg-card">
            <li v-for="i in initiatives" :key="i.id">
                <InitiativeRow :product-id="product.id" :initiative="i" />
            </li>
        </ul>

        <details
            v-if="deleted.length"
            class="rounded-card border bg-card text-sm"
        >
            <summary class="cursor-pointer px-5 py-3 font-medium">
                {{ $t('product:initiative.deleted', { n: deleted.length }) }}
            </summary>
            <ul class="divide-y border-t">
                <li
                    v-for="d in deleted"
                    :key="d.id"
                    class="flex flex-wrap items-center gap-3 px-5 py-2"
                >
                    <bdi class="min-w-0 flex-1">{{ d.title }}</bdi>
                    <bdi class="text-muted-foreground">{{
                        formatDateTime(d.deleted_at)
                    }}</bdi>
                    <span
                        v-if="d.outside && !may.share"
                        class="text-muted-foreground"
                        >{{ $t('product:outside.locked') }}</span
                    >
                    <Button
                        v-else-if="product.state === 'active'"
                        size="sm"
                        variant="secondary"
                        @click="restore(d.id)"
                        >{{ $t('product:initiative.restore') }}</Button
                    >
                </li>
            </ul>
        </details>
    </div>

    <InitiativeDialog
        v-if="editable"
        v-model:open="creating"
        :product-id="product.id"
        :initiative="null"
        :people="people ?? []"
        :goals="goals ?? []"
        :share="may.share"
    />
</template>
