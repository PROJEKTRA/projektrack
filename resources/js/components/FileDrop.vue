<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { Upload } from '@lucide/vue';
import { ref, useId } from 'vue';
import FieldHint from '@/components/FieldHint.vue';
import InputError from '@/components/InputError.vue';

/*
 * A large area a file is dropped on or chosen from (S-1742). The server checks the type and size
 * of what arrives; the help text says both.
 */
defineProps<{
    name: string;
    label: string;
    help: string;
    accept: string;
    error?: string;
    /** Explains the field in a small window beside it (S-1815). */
    hint?: string;
}>();

const file = defineModel<File | null>({ required: true });
const id = useId();
const over = ref(false);

// The value of the input is cleared before each choice: the same file, corrected, is a change again.
function take(files: FileList | File[] | null | undefined): void {
    file.value = files?.[0] ?? null;
}
</script>

<template>
    <div class="relative grid content-start gap-1.5">
        <label
            :for="id"
            class="flex min-h-32 cursor-pointer flex-col items-center justify-center gap-2 rounded-lg border-2 border-dashed p-4 text-center text-sm ring-ring transition-colors focus-within:ring-2 hover:bg-accent"
            :class="over ? 'border-primary bg-accent' : 'border-input'"
            data-test="file-drop"
            @dragover.prevent="over = true"
            @dragleave="over = false"
            @drop.prevent="
                over = false;
                take($event.dataTransfer?.files);
            "
        >
            <Upload class="size-6 text-muted-foreground" aria-hidden="true" />
            <span class="font-medium">{{ label }}</span>
            <bdi v-if="file" data-test="file-name">{{ file.name }}</bdi>
            <span class="text-muted-foreground">{{ help }}</span>
            <input
                :id="id"
                type="file"
                :name="name"
                :accept="accept"
                class="sr-only"
                :aria-invalid="error ? true : undefined"
                :aria-describedby="hint ? `${id}-hint` : undefined"
                @click="($event.target as HTMLInputElement).value = ''"
                @change="take(($event.target as HTMLInputElement).files)"
            />
        </label>
        <!-- Beside the label, which would open the choice of a file on a click. -->
        <div v-if="hint" class="absolute end-3 top-4">
            <FieldHint :id="`${id}-hint`" :label :text="hint" />
        </div>
        <InputError :message="error" />
    </div>
</template>
