<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { useId } from 'vue';
import InputError from '@/components/InputError.vue';
import { Label } from '@/components/ui/label';

defineProps<{
    name: string;
    label: string;
    error?: string;
    rows?: number;
    maxlength?: number;
    required?: boolean;
}>();

const value = defineModel<string>({ required: true });
const id = useId();
</script>

<template>
    <div class="grid content-start gap-1.5">
        <Label :for="id">{{ label }}</Label>
        <textarea
            :id="id"
            v-model="value"
            :name="name"
            :rows="rows ?? 4"
            :maxlength="maxlength"
            :required="required"
            dir="auto"
            class="w-full rounded-input border border-input bg-transparent px-3 py-2 text-sm shadow-xs focus-visible:ring-[3px] focus-visible:ring-ring focus-visible:outline-hidden"
            :aria-invalid="error ? true : undefined"
        />
        <InputError :message="error" />
    </div>
</template>
