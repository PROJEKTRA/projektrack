<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import { Label } from '@/components/ui/label';

defineProps<{
    name: string;
    label: string;
    errors: Record<string, string | undefined>;
    rows?: number;
    maxlength?: number;
}>();

const model = defineModel<string>({ required: true });
</script>

<template>
    <div class="grid gap-2">
        <Label :for="name">{{ label }}</Label>
        <textarea
            :id="name"
            v-model="model"
            :name="name"
            :rows="rows ?? 4"
            :maxlength="maxlength"
            dir="auto"
            class="w-full rounded-input border border-input bg-transparent px-3 py-2 text-base shadow-xs focus-visible:ring-[3px] focus-visible:ring-ring focus-visible:outline-hidden md:text-sm"
        ></textarea>
        <InputError :message="errors[name]" />
    </div>
</template>
