<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    Proprietary. Not part of the Community Edition.
-->
<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import PortalIdeaController from '@/actions/Modules/Product/Http/PortalIdeaController';
import { Badge } from '@/components/ui/badge';
import { formatDateTime } from '@/i18n/formats';
import PortalVote from '../../components/PortalVote.vue';
import type { PortalIdea } from '../../types';

/** One idea as a customer may read it: the own words only for the customer who sent it (S-2071). */
defineProps<{ idea: PortalIdea }>();
</script>

<template>
    <Head :title="idea.title" />

    <Link
        :href="PortalIdeaController.index.url()"
        class="text-sm text-link underline-offset-4 hover:underline"
        >{{ $t('product:portal.back') }}</Link
    >
    <header class="space-y-2">
        <div class="flex flex-wrap items-center gap-3">
            <h1 class="text-xl font-semibold break-words">
                <bdi>{{ idea.title }}</bdi>
            </h1>
            <Badge variant="secondary" data-test="state">{{
                $t(`product:portal.state.${idea.state}`)
            }}</Badge>
        </div>
        <p class="text-sm text-muted-foreground">
            <bdi>{{ idea.product }}</bdi>
            <template v-if="idea.ours">
                · <bdi>{{ idea.by }}</bdi>
                <template v-if="idea.company">
                    · <bdi>{{ idea.company }}</bdi></template
                >
                · <bdi>{{ formatDateTime(idea.at ?? '') }}</bdi>
            </template>
        </p>
    </header>
    <p
        v-if="idea.description"
        class="break-words whitespace-pre-wrap"
        dir="auto"
    >
        {{ idea.description }}
    </p>
    <section
        class="space-y-1 border-s-2 border-primary ps-4"
        data-test="answer"
    >
        <h2 class="font-medium">{{ $t('product:portal.answer') }}</h2>
        <p
            v-if="idea.answer"
            class="break-words whitespace-pre-wrap"
            dir="auto"
        >
            {{ idea.answer }}
        </p>
        <p v-else class="text-muted-foreground">
            {{ $t('product:portal.no_answer') }}
            <template v-if="idea.state === 'new'">{{
                $t('product:portal.when')
            }}</template>
        </p>
    </section>
    <PortalVote :idea="idea" />
</template>
