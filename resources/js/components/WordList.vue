<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
// A list of words, each added with Enter, a comma or a choice from those already used (S-1813).
import { X } from '@lucide/vue';
import { ref } from 'vue';
import InputError from '@/components/InputError.vue';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

const props = defineProps<{
    name: string;
    label: string;
    hint: string;
    /** Says on the button of a word that it is taken out. */
    remove: (word: string) => string;
    suggestions: string[];
    error?: string;
}>();
const words = defineModel<string[]>({ required: true });
const typed = ref('');

/** What is typed becomes words; also when the window is saved with a word left in the field. */
function add(): void {
    const next = [...words.value];

    for (const word of typed.value.split(',').map((w) => w.trim())) {
        const known = next.some((w) => w.toLowerCase() === word.toLowerCase());

        if (word !== '' && !known) {
            next.push(word);
        }
    }

    typed.value = '';

    if (next.length !== words.value.length) {
        words.value = next;
    }
}

function input(event: Event): void {
    typed.value = (event.target as HTMLInputElement).value;

    // A choice from the list arrives as one change without typing.
    const chosen =
        !(event instanceof InputEvent) ||
        event.inputType === 'insertReplacementText';

    if (
        typed.value.includes(',') ||
        (chosen && props.suggestions.includes(typed.value))
    ) {
        add();
    }
}
</script>

<template>
    <div class="grid gap-2 sm:col-span-2">
        <Label :for="name">{{ label }}</Label>
        <ul v-if="words.length > 0" class="flex flex-wrap gap-1.5">
            <li
                v-for="word in words"
                :key="word"
                class="flex items-center gap-1 rounded-md border bg-muted/50 ps-2 text-sm"
            >
                <bdi>{{ word }}</bdi>
                <button
                    type="button"
                    class="flex size-7 items-center justify-center rounded-md hover:bg-muted focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                    :aria-label="remove(word)"
                    @click="words = words.filter((w) => w !== word)"
                >
                    <X class="size-3.5" aria-hidden="true" />
                </button>
            </li>
        </ul>
        <Input
            :id="name"
            :model-value="typed"
            dir="auto"
            :maxlength="60"
            autocomplete="off"
            :list="`${name}-used`"
            :aria-describedby="`${name}-hint`"
            @input="input"
            @keydown.enter.prevent="add"
            @blur="add"
        />
        <datalist :id="`${name}-used`">
            <option
                v-for="word in suggestions.filter((w) => !words.includes(w))"
                :key="word"
                :value="word"
            />
        </datalist>
        <p :id="`${name}-hint`" class="text-xs text-muted-foreground">
            {{ hint }}
        </p>
        <InputError :message="error" />
    </div>
</template>
