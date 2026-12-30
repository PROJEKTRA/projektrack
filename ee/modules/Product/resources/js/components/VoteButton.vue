<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    Proprietary. Not part of the Community Edition.
-->
<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { ChevronUp } from '@lucide/vue';
import { ref } from 'vue';
import IdeaController from '@/actions/Modules/Product/Http/IdeaController';
import { formatNumber } from '@/i18n/formats';
import type { Idea } from '../types';

/** Votes of an idea, and the own one: pressed again it is taken back. */
const props = defineProps<{
    productId: string;
    idea: Idea;
    disabled?: boolean;
}>();
const emit = defineEmits<{ voted: [] }>();
const busy = ref(false);

function toggle(): void {
    const to = [props.productId, props.idea.id] as [string, string];
    const stay = {
        preserveScroll: true,
        preserveState: true,
        onStart: () => (busy.value = true),
        onFinish: () => (busy.value = false),
        onSuccess: () => emit('voted'),
    };

    if (props.idea.voted) {
        router.delete(IdeaController.unvote.url(to), stay);
    } else {
        router.post(IdeaController.vote.url(to), {}, stay);
    }
}
</script>

<template>
    <button
        type="button"
        class="flex min-h-12 min-w-12 flex-col items-center justify-center rounded-lg border px-2 py-1 text-sm tabular-nums focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none enabled:hover:bg-muted disabled:opacity-70"
        :class="idea.voted && 'border-primary bg-primary/10 font-medium'"
        :aria-pressed="idea.voted"
        :aria-label="
            $t('product:idea.vote_for', { title: idea.title, n: idea.votes })
        "
        :disabled="disabled || busy"
        :data-test="`vote-${idea.id}`"
        @click="toggle"
    >
        <ChevronUp class="size-4" aria-hidden="true" />
        <bdi>{{ formatNumber(idea.votes) }}</bdi>
    </button>
</template>
