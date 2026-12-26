<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { nextTick, ref } from 'vue';
import DateInput from '@/components/DateInput.vue';

/** A value that turns into its input when somebody chooses it. */
const props = defineProps<{
    label: string;
    text: string;
    value: string;
    kind?: 'choice' | 'date' | 'text';
    options?: { value: string; text: string }[];
}>();
const emit = defineEmits<{ open: []; save: [value: string] }>();

const editing = ref(false);
const draft = ref('');
const input = ref<{ focus: () => void } | null>(null);
const day = ref<{ focus: () => void; understood: () => boolean } | null>(null);
const button = ref<HTMLButtonElement | null>(null);

async function edit(): Promise<void> {
    emit('open');
    draft.value = props.value;
    editing.value = true;
    await nextTick();
    (day.value ?? input.value)?.focus();
}

async function close(save: boolean, back = true): Promise<void> {
    if (!editing.value) {
        return;
    }

    // A day that was not understood takes no date away.
    const understood = day.value?.understood() ?? true;
    editing.value = false;

    if (
        save &&
        understood &&
        draft.value !== props.value &&
        (props.kind !== 'text' || draft.value.trim() !== '')
    ) {
        emit('save', draft.value);
    }

    if (back) {
        await nextTick();
        button.value?.focus();
    }
}
</script>

<template>
    <select
        v-if="editing && (kind ?? 'choice') === 'choice'"
        ref="input"
        v-model="draft"
        class="h-8 max-w-48 rounded-input border border-input bg-background px-2 text-sm"
        :aria-label="label"
        @change="close(true)"
        @blur="close(false, false)"
        @keydown.esc.stop="close(false)"
    >
        <option v-for="o in options ?? []" :key="o.value" :value="o.value">
            {{ o.text }}
        </option>
    </select>
    <DateInput
        v-else-if="editing && kind === 'date'"
        ref="day"
        v-model="draft"
        class="w-40"
        :aria-label="label"
        @blur="close(true, false)"
        @keydown.enter.prevent="close(true)"
        @keydown.esc.stop="close(false)"
    />
    <input
        v-else-if="editing"
        ref="input"
        v-model="draft"
        class="h-8 w-full rounded-input border border-input bg-background px-2 text-sm"
        type="text"
        :maxlength="255"
        :aria-label="label"
        dir="auto"
        @blur="close(true, false)"
        @keydown.enter.prevent="close(true)"
        @keydown.esc.stop="close(false)"
    />
    <button
        v-else
        ref="button"
        type="button"
        class="-mx-1 min-h-6 min-w-6 rounded px-1 text-start hover:bg-accent focus-visible:ring-[3px] focus-visible:ring-ring focus-visible:outline-hidden"
        :aria-label="$t('work:inline', { field: label, value: text })"
        @click="edit"
    >
        <bdi>{{ text }}</bdi>
    </button>
</template>
