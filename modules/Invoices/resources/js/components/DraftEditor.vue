<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import EditorLayout from '@/components/EditorLayout.vue';
import { Button } from '@/components/ui/button';

/** The editor of an invoice draft (S-1742): the shared editor with its two actions. */
defineProps<{
    title: string;
    processing: boolean;
    /** The names of the two steps: fields, preview. */
    steps: string[];
    /** Whether the draft may be issued from here. */
    finish: boolean;
    /** Asked at the moment of leaving, so it is never out of date. */
    unsaved: () => boolean;
}>();
const emit = defineEmits<{ save: []; finish: []; close: [] }>();
</script>

<template>
    <EditorLayout
        :title="title"
        :processing="processing"
        :steps="steps"
        :unsaved="unsaved"
        data-test="draft-editor"
        @save="emit('save')"
        @close="emit('close')"
    >
        <template #actions="{ check }">
            <Button
                type="submit"
                class="min-h-10"
                :variant="finish ? 'secondary' : 'default'"
                :disabled="processing"
                data-test="save-draft"
                >{{ $t('invoices:editor.save_draft') }}</Button
            >
            <Button
                v-if="finish"
                type="button"
                class="min-h-10"
                :disabled="processing"
                data-test="finish-draft"
                @click="check() && emit('finish')"
                >{{ $t('invoices:editor.finish') }}</Button
            >
        </template>
        <slot />
        <template v-if="$slots.preview" #preview>
            <slot name="preview" />
        </template>
    </EditorLayout>
</template>
