<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { computed, nextTick, ref, useId, watch } from 'vue';
import InputError from '@/components/InputError.vue';
import { Label } from '@/components/ui/label';
import { choiceName, naming } from '../people';
import type { Named } from '../types';

const props = defineProps<{
    name: string;
    label: string;
    error?: string;
    rows?: number;
    maxlength?: number;
    required?: boolean;
    /** Who can be named after "@" (S-1755). */
    people?: Named[];
}>();

const value = defineModel<string>({ required: true });
const id = useId();
const area = ref<HTMLTextAreaElement | null>(null);
const list = ref<HTMLUListElement | null>(null);
const caret = ref(0);
const open = ref(false);
const active = ref(0);
const found = computed(() =>
    naming(value.value, caret.value, props.people ?? []),
);
const offers = computed(() => (open.value ? found.value.offers : []));

// At the end of a panel the list opens below what is in view.
watch(
    [offers, active],
    () => {
        list.value?.scrollIntoView?.({ block: 'nearest' });
        list.value?.children[active.value]?.scrollIntoView?.({
            block: 'nearest',
        });
    },
    { flush: 'post' },
);

function look(): void {
    caret.value = area.value?.selectionStart ?? value.value.length;
    active.value = 0;
    open.value = true;
}

async function take(index: number): Promise<void> {
    const { from, to } = found.value;
    const before = `${value.value.slice(0, from)}@${offers.value[index].name} `;
    open.value = false;
    value.value = before + value.value.slice(to);
    await nextTick();
    area.value?.focus();
    area.value?.setSelectionRange(before.length, before.length);
}

function press(event: KeyboardEvent): void {
    const n = offers.value.length;

    if (n === 0 || event.isComposing) {
        return;
    }

    if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
        active.value =
            (active.value + (event.key === 'ArrowDown' ? 1 : -1) + n) % n;
    } else if (event.key === 'Enter' && !event.shiftKey) {
        void take(active.value);
    } else if (event.key === 'Escape') {
        open.value = false;
    } else {
        return;
    }

    // Neither a new line, nor closing the window around the field.
    event.preventDefault();
    event.stopPropagation();
}
</script>

<template>
    <div class="grid content-start gap-1.5">
        <Label :for="id">{{ label }}</Label>
        <div class="relative">
            <textarea
                :id="id"
                ref="area"
                v-model="value"
                :name="name"
                :rows="rows ?? 4"
                :maxlength="maxlength"
                :required="required"
                dir="auto"
                class="block w-full rounded-input border border-input bg-transparent px-3 py-2 text-sm shadow-xs focus-visible:ring-[3px] focus-visible:ring-ring focus-visible:outline-hidden"
                :aria-invalid="error ? true : undefined"
                :aria-autocomplete="people ? 'list' : undefined"
                :aria-controls="offers.length > 0 ? `${id}-list` : undefined"
                :aria-activedescendant="
                    offers.length > 0 ? `${id}-${active}` : undefined
                "
                @input="look"
                @click="look"
                @keyup.left="look"
                @keyup.right="look"
                @blur="open = false"
                @keydown="press"
            />
            <ul
                v-if="offers.length > 0"
                :id="`${id}-list`"
                ref="list"
                role="listbox"
                :aria-label="$t('work:mention')"
                class="absolute inset-x-0 top-full z-20 mt-1 max-h-60 overflow-y-auto rounded-md border bg-popover p-1 text-sm text-popover-foreground shadow-md"
            >
                <li
                    v-for="(p, i) in offers"
                    :id="`${id}-${i}`"
                    :key="p.id"
                    role="option"
                    :aria-selected="i === active"
                    class="flex min-h-10 cursor-pointer items-center rounded px-2 hover:bg-accent"
                    :class="i === active ? 'bg-accent' : ''"
                    @mousedown.prevent="take(i)"
                >
                    <bdi>{{ choiceName(p) }}</bdi>
                </li>
            </ul>
        </div>
        <InputError :message="error" />
    </div>
</template>
