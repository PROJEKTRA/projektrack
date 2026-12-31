<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { Search } from '@lucide/vue';
import { commandPaletteOpen } from '@/composables/useCommandPalette';

// The search in the middle of the top bar (S-2126); a phone has the magnifier instead.
const apple = /Mac|iPhone|iPad/.test(navigator.userAgent);
</script>

<template>
    <button
        type="button"
        class="flex h-10 w-full max-w-md min-w-32 cursor-pointer items-center gap-2 rounded-full border border-input bg-card px-4 text-sm text-muted-foreground outline-none hover:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50 max-sm:hidden"
        :aria-label="$t('core:nav.search')"
        aria-keyshortcuts="Control+K Meta+K"
        data-test="header-search"
        @click="commandPaletteOpen = true"
    >
        <Search class="size-4 shrink-0" aria-hidden="true" />
        <span class="truncate">{{ $t('core:nav.search') }}</span>
        <kbd
            dir="ltr"
            class="ms-auto shrink-0 font-sans text-xs max-lg:hidden"
            >{{ apple ? '⌘K' : $t('core:search.shortcut') }}</kbd
        >
    </button>
</template>
