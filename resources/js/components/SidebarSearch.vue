<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { Search } from '@lucide/vue';
import {
    SidebarMenu,
    SidebarMenuButton,
    SidebarMenuItem,
    useSidebar,
} from '@/components/ui/sidebar';
import { commandPaletteOpen } from '@/composables/useCommandPalette';

// A phone keeps the magnifier of the header: one search button at a time (S-1742).
const { isMobile } = useSidebar();
const apple = /Mac|iPhone|iPad/.test(navigator.userAgent);
</script>

<template>
    <SidebarMenu v-if="!isMobile">
        <SidebarMenuItem>
            <SidebarMenuButton
                class="h-10 cursor-pointer border border-sidebar-border group-data-[collapsible=icon]:border-0"
                :tooltip="$t('core:nav.search')"
                :aria-label="$t('core:nav.search')"
                aria-keyshortcuts="Control+K Meta+K"
                data-test="sidebar-search"
                @click="commandPaletteOpen = true"
            >
                <Search aria-hidden="true" />
                <span class="group-data-[collapsible=icon]:hidden">{{
                    $t('core:nav.search')
                }}</span>
                <kbd
                    dir="ltr"
                    class="ms-auto shrink-0 font-sans text-xs text-sidebar-foreground/70 group-data-[collapsible=icon]:hidden"
                    >{{ apple ? '⌘K' : $t('core:search.shortcut') }}</kbd
                >
            </SidebarMenuButton>
        </SidebarMenuItem>
    </SidebarMenu>
</template>
