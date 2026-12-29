<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    Proprietary. Not part of the Community Edition.
-->
<script setup lang="ts">
import TextField from '@/components/TextField.vue';

/** One short text in each language of the company. */
defineProps<{
    name: string;
    label: string;
    locales: { value: string; label: string }[];
    errors: Record<string, string | undefined>;
    maxlength: number;
}>();

const texts = defineModel<Record<string, string>>({ required: true });
</script>

<template>
    <fieldset class="space-y-2">
        <legend class="text-sm font-medium">{{ label }}</legend>
        <div class="grid gap-3 sm:grid-cols-2">
            <TextField
                v-for="l in locales"
                :key="l.value"
                :model-value="texts[l.value] ?? ''"
                :name="`${name}.${l.value}`"
                :label="l.label"
                :errors="errors"
                :maxlength="maxlength"
                @update:model-value="
                    texts = { ...texts, [l.value]: String($event ?? '') }
                "
            />
        </div>
        <p v-if="errors[name]" class="text-sm text-destructive" role="alert">
            {{ errors[name] }}
        </p>
    </fieldset>
</template>
