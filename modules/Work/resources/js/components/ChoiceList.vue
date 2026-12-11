<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import type { Named } from '../types';

/** Several of a list, as check boxes. */
defineProps<{
    name: string;
    label: string;
    hint?: string;
    error?: string;
    options: Named[];
}>();

const value = defineModel<string[]>({ required: true });
</script>

<template>
    <fieldset class="grid content-start gap-1.5">
        <legend class="mb-1.5 text-sm font-medium">{{ label }}</legend>
        <p v-if="hint" class="text-sm text-muted-foreground">{{ hint }}</p>
        <div class="grid max-h-40 gap-1 overflow-y-auto rounded-md border p-2">
            <label
                v-for="o in options"
                :key="o.id"
                class="flex items-center gap-2 text-sm"
            >
                <input
                    v-model="value"
                    type="checkbox"
                    class="size-4"
                    :name="name"
                    :value="o.id"
                />
                <bdi>{{ o.name }}</bdi>
            </label>
        </div>
        <InputError :message="error" />
    </fieldset>
</template>
