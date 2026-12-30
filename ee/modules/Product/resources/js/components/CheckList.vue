<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    Proprietary. Not part of the Community Edition.
-->
<script setup lang="ts">
import { useId } from 'vue';
import InputError from '@/components/InputError.vue';
import type { Named } from '../types';

/** Several of a list, as check boxes. */
defineProps<{
    label: string;
    hint?: string;
    error?: string;
    options: Named[];
}>();

const value = defineModel<string[]>({ required: true });
const hintId = useId();
</script>

<template>
    <fieldset class="grid content-start gap-1.5" :aria-describedby="hintId">
        <legend class="mb-1.5 text-sm font-medium">{{ label }}</legend>
        <p v-if="hint" :id="hintId" class="text-sm text-muted-foreground">
            {{ hint }}
        </p>
        <div class="grid max-h-48 gap-1 overflow-y-auto rounded-md border p-2">
            <label
                v-for="o in options"
                :key="o.id"
                class="flex items-center gap-2 rounded px-1 text-sm pointer-coarse:min-h-10"
            >
                <input
                    v-model="value"
                    type="checkbox"
                    class="size-4"
                    :value="o.id"
                />
                <bdi>{{ o.name }}</bdi>
            </label>
        </div>
        <InputError :message="error" />
    </fieldset>
</template>
