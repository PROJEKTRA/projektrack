<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
// The assistant on every page: a button and Ctrl or Cmd + J (S-1861). Its dialog is part of the Business Edition.
import { usePage } from '@inertiajs/vue3';
import { MessageSquareText } from '@lucide/vue';
import { useEventListener } from '@vueuse/core';
import { computed, defineAsyncComponent, watch } from 'vue';
import type { Component } from 'vue';
import { Button } from '@/components/ui/button';
import { assistantOpen, forgetAssistantOf } from '@/lib/assistant';

const [load] = Object.values(
    import.meta.glob<{ default: Component }>(
        '../../../ee/modules/CommandWindow/resources/js/components/AssistantDialog.vue',
    ),
);
const Assistant = load ? defineAsyncComponent(load) : null;

const page = usePage();
const there = computed(
    () => Assistant !== null && page.props.commandWindow === true,
);

// Also when the session ended without "Log out" and somebody else signed in, with pages between that have no button.
watch(() => page.props.auth.user?.id, forgetAssistantOf, { immediate: true });

useEventListener('keydown', (event: KeyboardEvent) => {
    if (
        there.value &&
        (event.metaKey || event.ctrlKey) &&
        !event.altKey &&
        !event.shiftKey &&
        event.key.toLowerCase() === 'j'
    ) {
        event.preventDefault();
        assistantOpen.value = !assistantOpen.value;
    }
});
</script>

<template>
    <template v-if="there">
        <Button
            size="icon"
            variant="ghost"
            :aria-label="$t('command_window:open')"
            :title="$t('command_window:open')"
            data-test="assistant"
            @click="assistantOpen = true"
            ><MessageSquareText class="size-5" aria-hidden="true"
        /></Button>
        <component :is="Assistant" v-if="assistantOpen" />
    </template>
</template>
