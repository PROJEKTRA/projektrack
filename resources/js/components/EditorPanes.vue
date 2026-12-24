<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { useMediaQuery } from '@vueuse/core';
import { nextTick } from 'vue';
import { Button } from '@/components/ui/button';

/**
 * The fields and the preview of a document (S-1703): side by side from 1024 px
 * (the parent makes the grid), below that width two steps. For the editor page
 * (EditorLayout) and the dialog (FormDialog).
 */
defineProps<{
    /** The names of the two steps: fields, preview. */
    steps?: string[];
    stepsClass?: string;
    fieldsClass: string | (string | false | undefined)[];
    previewClass: string;
}>();
/** Whether the preview step is open. */
const second = defineModel<boolean>('second', { required: true });

const large = useMediaQuery('(min-width: 1024px)');

/** The browser cannot point at a field that is out of sight in the second step. */
async function invalid(event: Event): Promise<void> {
    if (!second.value) {
        return;
    }

    second.value = false;
    await nextTick();
    (event.target as HTMLInputElement).reportValidity();
}
</script>

<template>
    <div
        v-if="$slots.preview && !large"
        class="flex gap-2 border-b py-2"
        :class="stepsClass"
    >
        <Button
            v-for="(name, i) in steps"
            :key="i"
            type="button"
            class="min-h-10 flex-1"
            :variant="second === (i === 1) ? 'default' : 'secondary'"
            :aria-pressed="second === (i === 1)"
            data-test="dialog-step"
            @click="second = i === 1"
            >{{ name }}</Button
        >
    </div>
    <div
        :class="[fieldsClass, second && 'max-lg:hidden']"
        @invalid.capture="invalid"
    >
        <slot />
    </div>
    <div v-if="$slots.preview && (large || second)" :class="previewClass">
        <slot name="preview" />
    </div>
</template>
