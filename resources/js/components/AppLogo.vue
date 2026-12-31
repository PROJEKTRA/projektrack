<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import AppLogoIcon from '@/components/AppLogoIcon.vue';
import markUrl from '../../brand/mark-white.png?inline';

// The tenant's brand (S-0911): its logo if it has one, else the licensor's mark
// (docs/ux/brand.md section 10), else the neutral mark.
const page = usePage();
const brand = computed(() => page.props.brand);
</script>

<template>
    <!-- A logo that leaves no room for the name gets a line of its own (S-2125); the narrow menu shows its first square, where the mark is. -->
    <div class="flex min-w-0 flex-1 flex-wrap items-center gap-x-2 gap-y-1">
        <img
            v-if="brand.logoUrl"
            :src="brand.logoUrl"
            alt=""
            class="h-10 w-auto max-w-44 min-w-8 shrink-0 rounded-md object-contain group-data-[collapsible=icon]:h-8 group-data-[collapsible=icon]:w-8 group-data-[collapsible=icon]:object-cover group-data-[collapsible=icon]:object-left"
            :class="{ 'bg-logo-ground p-0.5': brand.logoLight }"
        />
        <div
            v-else-if="brand.licensorMark"
            class="flex aspect-square size-8 items-center justify-center rounded-[22%] bg-beam"
        >
            <img :src="markUrl" alt="" class="w-5" />
        </div>
        <div
            v-else
            class="flex aspect-square size-8 items-center justify-center rounded-md bg-sidebar-primary text-sidebar-primary-foreground"
        >
            <AppLogoIcon plain class="size-5 fill-current" />
        </div>
        <span
            class="min-w-0 flex-auto truncate text-start text-sm leading-tight font-semibold group-data-[collapsible=icon]:sr-only"
            >{{ brand.name }}</span
        >
    </div>
</template>
