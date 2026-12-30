<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    Proprietary. Not part of the Community Edition.
-->
<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { ThumbsUp } from '@lucide/vue';
import { ref } from 'vue';
import PortalIdeaController from '@/actions/Modules/Product/Http/PortalIdeaController';
import { Button } from '@/components/ui/button';
import type { PortalIdea } from '../types';

/** A customer supports an idea, or takes that back (S-2071). The number only where the product shows it. */
const props = defineProps<{ idea: PortalIdea }>();
const busy = ref(false);

function toggle(): void {
    const stay = {
        preserveScroll: true,
        preserveState: true,
        onStart: () => (busy.value = true),
        onFinish: () => (busy.value = false),
    };

    if (props.idea.voted) {
        router.delete(PortalIdeaController.unvote.url(props.idea.id), stay);
    } else {
        router.post(PortalIdeaController.vote.url(props.idea.id), {}, stay);
    }
}
</script>

<template>
    <div class="flex flex-wrap items-center gap-2 text-sm">
        <template v-if="idea.voted">
            <span class="inline-flex items-center gap-1.5 font-medium"
                ><ThumbsUp class="size-4" aria-hidden="true" />{{
                    $t('product:portal.voted')
                }}</span
            >
            <Button
                v-if="idea.open"
                size="sm"
                variant="ghost"
                :disabled="busy"
                :aria-label="
                    $t('product:portal.unvote_for', { title: idea.title })
                "
                data-test="unvote"
                @click="toggle"
                >{{ $t('product:portal.unvote') }}</Button
            >
        </template>
        <Button
            v-else-if="idea.open"
            size="sm"
            variant="outline"
            :disabled="busy"
            :aria-label="$t('product:portal.vote_for', { title: idea.title })"
            data-test="vote"
            @click="toggle"
            ><ThumbsUp class="size-4" aria-hidden="true" />{{
                $t('product:portal.vote')
            }}</Button
        >
        <span v-if="idea.votes !== null" class="text-muted-foreground">{{
            $t('product:portal.votes', { n: idea.votes })
        }}</span>
    </div>
</template>
