<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    Proprietary. Not part of the Community Edition.
-->
<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import TextareaField from '@/components/TextareaField.vue';
import { Button } from '@/components/ui/button';

/**
 * One of five, and a comment who wants (S-1906). Shown behind the link of a mail and in the portal; nothing counts
 * before the button is pressed. A guest has no texts of modules, so the words come from outside.
 */
const props = defineProps<{
    to: string;
    score: number | null;
    comment: string | null;
    words: {
        text: string;
        comment: string;
        send: string;
        scores: string[];
    };
}>();

const form = useForm({ score: props.score, comment: props.comment ?? '' });
</script>

<template>
    <form
        class="space-y-4"
        data-test="rate-form"
        @submit.prevent="form.post(to, { preserveScroll: true })"
    >
        <fieldset class="space-y-1">
            <legend class="mb-2">{{ words.text }}</legend>
            <label
                v-for="(word, i) in words.scores"
                :key="i"
                class="flex min-h-11 items-center gap-3 rounded-lg border px-3"
                ><input
                    v-model="form.score"
                    type="radio"
                    name="score"
                    :value="words.scores.length - i"
                />{{ word }}</label
            >
        </fieldset>
        <TextareaField
            v-model="form.comment"
            name="comment"
            :label="words.comment"
            :rows="3"
            :maxlength="2000"
            :errors="form.errors"
        />
        <p v-if="form.errors.score" class="text-destructive" role="alert">
            {{ form.errors.score }}
        </p>
        <Button type="submit" :disabled="form.processing || !form.score">{{
            words.send
        }}</Button>
    </form>
</template>
