<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { computed, nextTick, ref, useId } from 'vue';
import SearchController from '@/actions/Modules/Work/Http/SearchController';
import InputError from '@/components/InputError.vue';
import { Label } from '@/components/ui/label';
import { suggest } from '../pql';
import type { Word } from '../pql';

/** The query language with what fits next below the input. */
defineProps<{ error?: string; label?: string }>();
const value = defineModel<string>({ required: true });
const emit = defineEmits<{ search: [] }>();

const id = useId();
const input = ref<HTMLInputElement | null>(null);
const words = ref<Word[]>([]);
const caret = ref(0);
const open = ref(false);
const active = ref(-1);
const found = computed(() => suggest(value.value, caret.value, words.value));

async function load(): Promise<void> {
    if (words.value.length > 0) {
        return;
    }

    const response = await fetch(SearchController.words.url(), {
        headers: { Accept: 'application/json' },
    });

    if (response.ok) {
        words.value = ((await response.json()) as { fields: Word[] }).fields;
    }
}

function look(): void {
    caret.value = input.value?.selectionStart ?? value.value.length;
    active.value = -1;
    open.value = true;
}

async function take(index: number): Promise<void> {
    const { from, to, offers } = found.value;
    const offer = offers[index];

    if (!offer) {
        return;
    }

    const before = value.value.slice(0, from) + offer.insert + ' ';
    value.value = before + value.value.slice(to).trimStart();
    await nextTick();
    input.value?.focus();
    input.value?.setSelectionRange(before.length, before.length);
    look();
}

function press(event: KeyboardEvent): void {
    const n = found.value.offers.length;

    if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
        event.preventDefault();

        if (!open.value) {
            look();
        } else if (n > 0) {
            const step = event.key === 'ArrowDown' ? 1 : -1;
            active.value =
                active.value < 0 && step < 0
                    ? n - 1
                    : (active.value + step + n) % n;
        }
    } else if (event.key === 'Enter') {
        event.preventDefault();

        if (open.value && active.value >= 0) {
            void take(active.value);
        } else {
            open.value = false;
            emit('search');
        }
    } else if (event.key === 'Escape' && open.value) {
        event.preventDefault();
        open.value = false;
    }
}

defineExpose({ focus: () => input.value?.focus() });
</script>

<template>
    <div class="relative grid gap-1.5">
        <Label :for="id">{{ label ?? $t('work:pql.label') }}</Label>
        <input
            :id="id"
            ref="input"
            v-model="value"
            type="text"
            name="pql"
            class="h-9 w-full rounded-input border border-input bg-transparent px-3 font-mono text-sm shadow-xs focus-visible:ring-[3px] focus-visible:ring-ring focus-visible:outline-hidden"
            role="combobox"
            autocomplete="off"
            autocapitalize="off"
            spellcheck="false"
            dir="auto"
            maxlength="4000"
            :placeholder="$t('work:pql.example')"
            :aria-expanded="open && found.offers.length > 0"
            :aria-controls="`${id}-list`"
            :aria-activedescendant="active >= 0 ? `${id}-${active}` : undefined"
            :aria-describedby="`${id}-hint`"
            aria-autocomplete="list"
            :aria-invalid="error ? true : undefined"
            @focus="load().then(look)"
            @input="look"
            @click="look"
            @blur="open = false"
            @keydown="press"
        />
        <ul
            v-show="open && found.offers.length > 0"
            :id="`${id}-list`"
            role="listbox"
            :aria-label="$t('work:pql.offers')"
            class="absolute inset-x-0 top-full z-20 mt-1 max-h-72 overflow-y-auto rounded-md border bg-popover p-1 text-sm text-popover-foreground shadow-md"
        >
            <li
                v-for="(o, i) in found.offers"
                :id="`${id}-${i}`"
                :key="o.insert"
                role="option"
                :aria-selected="i === active"
                class="flex cursor-pointer gap-2 rounded px-2 py-1 hover:bg-accent"
                :class="i === active ? 'bg-accent' : ''"
                @mousedown.prevent="take(i)"
            >
                <bdi>{{ o.text }}</bdi>
                <bdi v-if="o.hint" class="text-muted-foreground">{{
                    o.hint
                }}</bdi>
            </li>
        </ul>
        <p :id="`${id}-hint`" class="text-sm text-muted-foreground">
            {{ $t('work:pql.hint') }}
        </p>
        <InputError :message="error" />
    </div>
</template>
