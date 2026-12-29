<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    Proprietary. Not part of the Community Edition.
-->
<script setup lang="ts">
import { Paperclip, X } from '@lucide/vue';
import { useId } from 'vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';

/** Files of one message, chosen in one step or in several. */
defineProps<{ label: string; error?: string }>();

const files = defineModel<File[]>({ required: true });
const id = useId();

function add(event: Event): void {
    const input = event.target as HTMLInputElement;
    files.value = [...files.value, ...(input.files ?? [])];
    // The same file, corrected, is a change again.
    input.value = '';
}
</script>

<template>
    <div class="space-y-2">
        <ul v-if="files.length > 0" class="space-y-1 text-sm">
            <li
                v-for="(file, i) in files"
                :key="i"
                class="flex items-center gap-2"
            >
                <bdi class="min-w-0 break-all">{{ file.name }}</bdi>
                <Button
                    type="button"
                    size="icon"
                    variant="ghost"
                    :aria-label="
                        $t('servicedesk:portal.file_remove', {
                            name: file.name,
                        })
                    "
                    @click="files = files.filter((_, n) => n !== i)"
                    ><X class="size-4" aria-hidden="true"
                /></Button>
            </li>
        </ul>
        <!-- The browser's own file field speaks its own language: a labelled button does the choosing. -->
        <Button as-child size="sm" variant="outline">
            <label
                :for="id"
                class="cursor-pointer focus-within:ring-2 focus-within:ring-ring"
                ><Paperclip class="size-4" aria-hidden="true" />{{ label
                }}<input
                    :id="id"
                    type="file"
                    multiple
                    class="sr-only"
                    data-test="files"
                    @change="add"
            /></label>
        </Button>
        <InputError :message="error" />
    </div>
</template>
