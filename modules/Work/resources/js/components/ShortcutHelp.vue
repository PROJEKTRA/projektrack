<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { Keyboard } from '@lucide/vue';
import { Button } from '@/components/ui/button';
import { keysOpen } from '@/lib/shortcuts';
</script>

<template>
    <Button
        size="icon"
        variant="ghost"
        :aria-label="$t('core:keys.title')"
        :title="$t('core:keys.title')"
        @click="keysOpen = true"
        ><Keyboard class="size-4" aria-hidden="true"
    /></Button>
</template>
