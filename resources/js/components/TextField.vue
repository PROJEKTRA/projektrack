<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { computed, ref, useId, watch } from 'vue';
import FieldHint from '@/components/FieldHint.vue';
import InputError from '@/components/InputError.vue';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { readDecimal, showAmount, showDecimal } from '@/lib/decimal';

const props = defineProps<{
    name: string;
    label: string;
    errors: Record<string, string | undefined>;
    type?: string;
    maxlength?: number;
    required?: boolean;
    autocomplete?: string;
    /** The keyboard a touch screen shows, e.g. `decimal` for a quantity. */
    inputmode?: 'decimal' | 'numeric';
    /** A number in the format of the person; so is every field with the `decimal` keyboard. */
    decimal?: boolean;
    /** A decimal field that shows an amount with its thousands: 1.500,00. */
    grouped?: boolean;
    /** What a difficult field is for, with an example; opened by a sign beside the label. */
    hint?: string;
    /** What counts while the field is empty. */
    placeholder?: string;
}>();

const value = defineModel<string | number | null>({ required: true });
const id = useId();

// The model holds the plain number the server reads, the field what the person writes: 1250.50 and 1.250,50.
const isDecimal = computed(
    () => props.decimal || props.inputmode === 'decimal',
);
const shown = () =>
    isDecimal.value
        ? (props.grouped ? showAmount : showDecimal)(String(value.value ?? ''))
        : (value.value ?? '');
const text = ref(shown());

watch([value, isDecimal], () => {
    // Not while the person types this very number.
    if (
        !isDecimal.value ||
        readDecimal(String(text.value)) !== String(value.value ?? '')
    ) {
        text.value = shown();
    }
});

function write(typed: string | number): void {
    text.value = typed;
    value.value = isDecimal.value ? readDecimal(String(typed)) : typed;
}

/** Left: the field says how the number was read. */
function leave(): void {
    if (isDecimal.value) {
        text.value = shown();
    }
}
</script>

<template>
    <div class="grid content-start gap-1.5">
        <div class="flex items-center gap-1">
            <Label :for="id">{{ label }}</Label>
            <FieldHint v-if="hint" :id="`${id}-hint`" :label :text="hint" />
        </div>
        <Input
            :id="id"
            :model-value="text"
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
            @update:model-value="write"
            @change="leave"
        />
        <InputError :message="errors[name]" />
    </div>
</template>
