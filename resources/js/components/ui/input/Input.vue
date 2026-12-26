<script setup lang="ts">
import type { HTMLAttributes } from 'vue';
import { computed, getCurrentInstance, useAttrs } from 'vue';
import { useVModel } from '@vueuse/core';
import DateInput from '@/components/DateInput.vue';
import { cn } from '@/lib/utils';

const props = defineProps<{
    defaultValue?: string | number;
    modelValue?: string | number;
    class?: HTMLAttributes['class'];
}>();

const emits = defineEmits<{
    (e: 'update:modelValue', payload: string | number): void;
}>();

const modelValue = useVModel(props, 'modelValue', emits, {
    passive: true,
    defaultValue: props.defaultValue,
});

// A page with a model decides which day counts: in place of an empty one it may put a usual day.
const listens = Boolean(
    getCurrentInstance()?.vnode.props?.['onUpdate:modelValue'],
);
const day = computed(() =>
    String((listens ? props.modelValue : modelValue.value) ?? ''),
);

// Structured values (e-mail, URL, phone, numbers, passwords) are written left
// to right in every language (ADR-0005 section 8). An explicit dir wins.
const LTR_TYPES = new Set(['email', 'url', 'tel', 'number', 'password']);
const attrs = useAttrs();
// A date gets a field in the format and calendar of the person, not of the browser (S-1807).
const dir = computed(() =>
    LTR_TYPES.has(String(attrs.type ?? '')) ? 'ltr' : undefined,
);
</script>

<template>
    <DateInput
        v-if="attrs.type === 'date'"
        :model-value="day"
        :class="props.class"
        @update:model-value="modelValue = $event"
    />
    <input
        v-else
        v-model="modelValue"
        :dir="dir"
        data-slot="input"
        :class="
            cn(
                'h-9 w-full min-w-0 rounded-input border border-input bg-transparent px-3 py-1 text-base shadow-xs outline-hidden transition-[color,box-shadow] selection:bg-primary selection:text-primary-foreground file:inline-flex file:h-7 file:border-0 file:bg-transparent file:text-sm file:font-medium file:text-foreground placeholder:text-muted-foreground disabled:pointer-events-none disabled:cursor-not-allowed disabled:opacity-50 md:text-sm dark:bg-input/30 pointer-coarse:h-10',
                'focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring',
                'aria-invalid:border-destructive aria-invalid:ring-destructive',
                props.class,
            )
        "
    />
</template>
