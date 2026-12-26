<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { useId } from 'vue';
import FieldHint from '@/components/FieldHint.vue';
import InputError from '@/components/InputError.vue';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

defineProps<{
    name: string;
    label: string;
    errors: Record<string, string | undefined>;
    type?: string;
    maxlength?: number;
    required?: boolean;
    autocomplete?: string;
    /** The keyboard a touch screen shows, e.g. `decimal` for a quantity. */
    inputmode?: 'decimal' | 'numeric';
    /** What a difficult field is for, with an example; opened by a sign beside the label. */
    hint?: string;
    /** What counts while the field is empty. */
    placeholder?: string;
}>();

const value = defineModel<string | number | null>({ required: true });
const id = useId();
</script>

<template>
    <div class="grid content-start gap-1.5">
        <div class="flex items-center gap-1">
            <Label :for="id">{{ label }}</Label>
            <FieldHint v-if="hint" :id="`${id}-hint`" :label :text="hint" />
        </div>
        <Input
            :id="id"
            :model-value="value ?? ''"
            :name="name"
            :type="type ?? 'text'"
            :maxlength="maxlength"
            :required="required"
            :autocomplete="autocomplete"
            :inputmode="inputmode"
            :placeholder="placeholder"
            :aria-invalid="errors[name] ? true : undefined"
            :aria-describedby="hint ? `${id}-hint` : undefined"
            dir="auto"
            @update:model-value="value = $event"
        />
        <InputError :message="errors[name]" />
    </div>
</template>
