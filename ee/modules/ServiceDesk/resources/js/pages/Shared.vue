<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    Proprietary. Not part of the Community Edition.
-->
<script setup lang="ts">
import { Head, useForm } from '@inertiajs/vue3';
import { Button } from '@/components/ui/button';
import RateForm from '../components/RateForm.vue';

/**
 * Stops mails about requests with the link of a mail (S-1974), or asks how satisfied the contact is (S-1906). Opening the page stops nothing: a mail program may do
 * that by itself. A guest has no texts of modules, so every word comes with the page.
 */
defineProps<{
    rating?: {
        number: string;
        subject: string;
        state: 'ask' | 'thanks' | 'many' | 'over' | 'stopped';
        stop: string;
    };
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

    <div
        v-if="rating"
        :lang="locale"
        :dir="dir"
        class="space-y-4 text-sm"
        data-test="rating"
    >
        <p class="font-medium break-words">
            <bdi>{{ rating.number }}</bdi> <bdi>{{ rating.subject }}</bdi>
        </p>
        <RateForm
            v-if="rating.state === 'ask'"
            :to="here"
            :score="null"
            comment=""
            :words="{
                text: words.text!,
                comment: words.comment!,
                send: words.send!,
                scores: [5, 4, 3, 2, 1].map((n) => words[`score${n}`]!),
            }"
        />
        <p v-else role="status" data-test="said">{{ words[rating.state] }}</p>
        <Button
            v-if="rating.state === 'thanks'"
            as-child
            variant="outline"
            class="me-4"
            ><a :href="here">{{ words.again }}</a></Button
        >
        <Button
            v-if="rating.state !== 'stopped'"
            variant="link"
            class="h-auto p-0 whitespace-normal"
            :disabled="form.processing"
            data-test="stop-asking"
            @click="form.post(rating.stop)"
            >{{ words.stop }}</Button
        >
    </div>
    <div v-else :lang="locale" :dir="dir" class="space-y-4 text-sm">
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
