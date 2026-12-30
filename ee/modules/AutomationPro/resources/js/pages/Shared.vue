<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    Proprietary. Not part of the Community Edition.
-->
<script setup lang="ts">
import { Head, useForm } from '@inertiajs/vue3';
import { computed } from 'vue';
import InputError from '@/components/InputError.vue';
import TextField from '@/components/TextField.vue';
import { Button } from '@/components/ui/button';

/**
 * A question to a contact of a customer, as they see it behind the link
 * (S-2000). A guest has no texts of modules: every word comes with it.
 */
const props = defineProps<{
    locale: string;
    dir: 'ltr' | 'rtl';
    seller: string;
    text: string;
    until: string;
    note: string;
    seen: string;
    open: boolean;
    state: string;
    comment: string | null;
    words: Record<string, string>;
    here: string;
}>();

defineOptions({
    layout: (page: { seller: string; words: Record<string, string> }) => ({
        title: page.words.title,
        description: page.seller,
        wide: true,
    }),
});

const form = useForm({ name: '', comment: '' });
const errors = computed(
    () => form.errors as Record<string, string | undefined>,
);

function answer(action: 'approve' | 'refuse'): void {
    form.transform((data) => ({ ...data, seen: props.seen })).post(
        `${props.here}/${action}`,
    );
}
</script>

<template>
    <Head :title="words.title" />

    <article :lang="locale" :dir="dir" class="space-y-6 text-sm">
        <p
            v-if="state"
            class="rounded-lg border p-4 font-medium"
            data-test="question-state"
            role="status"
        >
            {{ state }}
        </p>
        <div class="space-y-3 rounded-lg border p-4">
            <p
                dir="auto"
                class="text-base break-words whitespace-pre-wrap"
                data-test="question"
            >
                {{ text }}
            </p>
            <p v-if="open" class="text-muted-foreground">{{ until }}</p>
            <p
                v-if="comment"
                dir="auto"
                class="border-t pt-3 break-words whitespace-pre-wrap"
            >
                {{ comment }}
            </p>
        </div>

        <form
            v-if="open"
            class="grid gap-4 rounded-lg border p-4 sm:grid-cols-2"
            @submit.prevent="answer('approve')"
        >
            <TextField
                v-model="form.name"
                name="name"
                :maxlength="191"
                :label="words.your_name"
                :errors="errors"
                autocomplete="name"
                required
            />
            <TextField
                v-model="form.comment"
                name="comment"
                :maxlength="2000"
                :label="words.comment"
                :errors="errors"
            />
            <p class="text-muted-foreground sm:col-span-2" data-test="note">
                {{ note }}
            </p>
            <InputError class="sm:col-span-2" :message="errors.question" />
            <div class="flex flex-wrap gap-2 sm:col-span-2">
                <Button
                    type="submit"
                    :disabled="form.processing"
                    data-test="say-yes"
                    >{{ words.yes }}</Button
                >
                <Button
                    type="button"
                    variant="outline"
                    :disabled="form.processing"
                    data-test="say-no"
                    @click="answer('refuse')"
                    >{{ words.no }}</Button
                >
            </div>
        </form>
        <InputError v-else :message="errors.question" />
    </article>
</template>
