<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import AppContent from '@/components/AppContent.vue';
import AppShell from '@/components/AppShell.vue';
import AppSidebar from '@/components/AppSidebar.vue';
import AppSidebarHeader from '@/components/AppSidebarHeader.vue';
import ConfirmAgain from '@/components/ConfirmAgain.vue';
import PreviewBar from '@/components/PreviewBar.vue';
import ProductTour from '@/components/ProductTour.vue';
import TourStep from '@/components/TourStep.vue';
import { Toaster } from '@/components/ui/sonner';
import { welcome } from '@/lib/welcome';
import type { BreadcrumbItem } from '@/types';

type Props = {
    breadcrumbs?: BreadcrumbItem[];
};

withDefaults(defineProps<Props>(), {
    breadcrumbs: () => [],
});
</script>

<template>
    <AppShell variant="sidebar">
        <AppSidebar />
        <AppContent variant="sidebar" class="min-w-0 overflow-x-clip">
            <PreviewBar />
            <AppSidebarHeader :breadcrumbs="breadcrumbs" />
            <!-- After the header, so the Tab key reaches it early. -->
            <ProductTour />
            <slot />
            <!-- Room to scroll the end of the page clear of the tour's card (S-1714). -->
            <div
                v-if="welcome"
                aria-hidden="true"
                class="h-80 shrink-0 print:hidden"
                data-test="tour-room"
            />
        </AppContent>
        <TourStep />
        <ConfirmAgain />
        <Toaster />
    </AppShell>
</template>
