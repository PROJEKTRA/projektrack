<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    Proprietary. Not part of the Community Edition.
-->
<script setup lang="ts">
import { Head, useForm } from '@inertiajs/vue3';
import { Button } from '@/components/ui/button';

/**
 * Stops mails about requests with the link of a mail (S-1974). Opening the page stops nothing: a mail program may do
 * that by itself. A guest has no texts of modules, so every word comes with the page.
 */
defineProps<{
    locale: string;
    dir: 'ltr' | 'rtl';
    done: boolean | null;
    here: string;
    words: Record<string, string>;
}>();

defineOptions({
    layout: (page: { words: Record<string, string> }) => ({
        title: page.words.title,
    }),
});

const form = useForm({ what: 'request' });

function stop(what: string, here: string): void {
    form.what = what;
    form.post(here);
}
</script>

<template>
    <Head :title="words.title" />

    <div :lang="locale" :dir="dir" class="space-y-4 text-sm">
        <p v-if="done" role="status" data-test="stopped">{{ words.done }}</p>
        <template v-else>
            <p>{{ words.text }}</p>
            <Button
                class="w-full"
                :disabled="form.processing"
                data-test="stop-request"
                @click="stop('request', here)"
                >{{ words.request }}</Button
            >
            <Button
                class="w-full"
                variant="outline"
                :disabled="form.processing"
                data-test="stop-all"
                @click="stop('all', here)"
                >{{ words.all }}</Button
            >
        </template>
    </div>
</template>
