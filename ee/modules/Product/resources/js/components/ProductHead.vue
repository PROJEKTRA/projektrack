<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    Proprietary. Not part of the Community Edition.
-->
<script setup lang="ts">
import { Lock } from '@lucide/vue';
import { Badge } from '@/components/ui/badge';
import { COLORS } from '../types';
import ProductTabs from './ProductTabs.vue';

/** Name, state and the pages of a product; the actions of the page stand beside it. */
defineProps<{
    product: {
        id: string;
        key: string;
        name: string;
        color: string;
        state: string;
    };
    current: string;
}>();
</script>

<template>
    <div class="space-y-4">
        <div class="flex flex-wrap items-center gap-x-4 gap-y-2">
            <div class="flex min-w-0 flex-1 items-center gap-3">
                <span
                    class="size-3 shrink-0 rounded-full"
                    :class="COLORS[product.color]"
                    aria-hidden="true"
                ></span>
                <h1 class="min-w-0 text-3xl font-normal tracking-tight">
                    <bdi>{{ product.name }}</bdi>
                    <span class="ms-2 text-base text-muted-foreground"
                        ><bdi>{{ product.key }}</bdi></span
                    >
                </h1>
                <Badge v-if="product.state === 'closed'" variant="secondary"
                    ><Lock aria-hidden="true" />{{
                        $t('product:state.closed')
                    }}</Badge
                >
            </div>
            <div class="flex flex-wrap gap-2"><slot /></div>
        </div>
        <ProductTabs :product="product" :current="current" />
        <p
            v-if="product.state === 'closed'"
            class="rounded-lg border bg-muted/50 px-4 py-3 text-sm"
            role="note"
        >
            {{ $t('product:closed_hint') }}
        </p>
    </div>
</template>
