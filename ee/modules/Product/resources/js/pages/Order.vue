<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    Proprietary. Not part of the Community Edition.
-->
<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { computed } from 'vue';
import BacklogController from '@/actions/Modules/Product/Http/BacklogController';
import ProductController from '@/actions/Modules/Product/Http/ProductController';
import Heading from '@/components/Heading.vue';
import { Button } from '@/components/ui/button';
import { formatPlain } from '@/i18n/formats';
import { t } from '@/i18n/strings';
import type { Heading as ProductHeading, Named } from '../types';

/** What a project looks like with the order of the product, before it is taken over (S-1938). */
const props = defineProps<{
    product: ProductHeading;
    project: Named;
    rows: {
        id: string;
        key: string;
        title: string;
        was: number;
        now: number;
    }[];
    /** Taken over today: it can be undone. */
    taken: boolean;
}>();

defineOptions({
    layout: (page: { product: ProductHeading }) => ({
        breadcrumbs: [
            { title: t('product:title'), href: ProductController.index() },
            {
                title: page.product.name,
                href: ProductController.overview(page.product.id),
            },
            {
                title: t('product:backlog.title'),
                href: BacklogController.index(page.product.id),
            },
            { title: t('product:order.title') },
        ],
    }),
});

const changes = computed(() => props.rows.filter((r) => r.was !== r.now));

function take(): void {
    router.put(BacklogController.take.url(props.product.id), {
        project: props.project.id,
    });
}

function giveBack(): void {
    router.delete(
        BacklogController.giveBack.url(props.product.id, {
            query: { project: props.project.id },
        }),
    );
}
</script>

<template>
    <Head :title="`${$t('product:order.title')}: ${project.name}`" />

    <div class="max-w-3xl space-y-5 px-4 py-6">
        <Heading
            class="mb-0"
            :title="$t('product:order.of', { name: project.name })"
            :description="$t('product:order.preview')"
        />
        <div class="flex flex-wrap gap-2">
            <Button
                v-if="changes.length"
                data-test="take-order"
                @click="take"
                >{{ $t('product:order.take') }}</Button
            >
            <Button
                v-if="taken"
                variant="secondary"
                data-test="give-back"
                @click="giveBack"
                >{{ $t('product:order.back') }}</Button
            >
            <Button variant="ghost" as-child>
                <Link :href="BacklogController.index(product.id)">{{
                    $t('product:backlog.title')
                }}</Link>
            </Button>
        </div>
        <p v-if="changes.length === 0" class="text-sm" role="status">
            {{ $t('product:order.same') }}
        </p>
        <div class="overflow-x-auto rounded-card border bg-card">
            <table class="w-full text-sm">
                <thead>
                    <tr class="border-b text-start">
                        <th scope="col" class="px-3 py-2 text-start">
                            {{ $t('product:order.now') }}
                        </th>
                        <th scope="col" class="px-3 py-2 text-start">
                            {{ $t('product:order.was') }}
                        </th>
                        <th scope="col" class="px-3 py-2 text-start">
                            {{ $t('product:order.task') }}
                        </th>
                    </tr>
                </thead>
                <tbody>
                    <tr
                        v-for="r in rows"
                        :key="r.id"
                        class="border-b last:border-0"
                        :class="r.was !== r.now && 'bg-muted/50 font-medium'"
                    >
                        <td class="px-3 py-2 tabular-nums">
                            {{ formatPlain(r.now) }}
                        </td>
                        <td class="px-3 py-2 tabular-nums">
                            {{ formatPlain(r.was) }}
                        </td>
                        <td class="px-3 py-2">
                            <span class="me-2 text-muted-foreground"
                                ><bdi>{{ r.key }}</bdi></span
                            ><bdi>{{ r.title }}</bdi>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
    </div>
</template>
