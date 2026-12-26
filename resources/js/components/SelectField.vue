<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { useId } from 'vue';
import FieldHint from '@/components/FieldHint.vue';
import InputError from '@/components/InputError.vue';
import { Label } from '@/components/ui/label';

defineProps<{
    name: string;
    label: string;
    errors: Record<string, string | undefined>;
    options: { value: string; text: string }[];
    /** An empty choice does not count. */
    required?: boolean;
    /** What a difficult field is for, with an example; opened by a sign beside the label. */
    hint?: string;
}>();

const value = defineModel<string>({ required: true });
const id = useId();
</script>

<template>
    <div class="grid content-start gap-1.5">
        <div class="flex items-center gap-1">
            <Label :for="id">{{ label }}</Label>
            <FieldHint v-if="hint" :id="`${id}-hint`" :label :text="hint" />
        </div>
        <select
            :id="id"
            v-model="value"
            :name="name"
            :required="required"
            class="block h-9 w-full rounded-input border border-input bg-transparent px-3 text-base shadow-xs focus-visible:ring-[3px] focus-visible:ring-ring focus-visible:outline-hidden md:text-sm pointer-coarse:h-10"
            :aria-invalid="errors[name] ? true : undefined"
            :aria-describedby="hint ? `${id}-hint` : undefined"
        >
            <option
                v-for="option in options"
                :key="option.value"
                :value="option.value"
            >
                {{ option.text }}
            </option>
        </select>
        <InputError :message="errors[name]" />
    </div>
</template>
