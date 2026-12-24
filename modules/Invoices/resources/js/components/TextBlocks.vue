<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { Pencil, X } from '@lucide/vue';
import { computed, ref } from 'vue';
import TextBlockController from '@/actions/Modules/Invoices/Http/TextBlockController';
import SelectField from '@/components/SelectField.vue';
import TextareaField from '@/components/TextareaField.vue';
import TextField from '@/components/TextField.vue';
import { Button } from '@/components/ui/button';

export interface Block {
    id: string;
    kind: string;
    locale: string;
    name: string;
    body: string;
}

const props = defineProps<{
    blocks: Block[];
    kind: 'intro' | 'closing' | 'note';
    locale: string;
}>();

// A block is copied into the text: the text never follows the block afterwards.
const text = defineModel<string>({ required: true });
const chosen = ref('');
const naming = ref(false);
const name = ref('');
const errors = ref<Record<string, string | undefined>>({});
const mine = computed(() => props.blocks.filter((b) => b.kind === props.kind));

function insert(): void {
    const block = mine.value.find((b) => b.id === chosen.value);
    if (block) {
        text.value = block.body;
    }
    chosen.value = '';
}

function save(): void {
    router.post(
        TextBlockController.store.url(),
        {
            name: name.value,
            kind: props.kind,
            locale: props.locale,
            body: text.value,
        },
        {
            preserveScroll: true,
            onError: (e) => (errors.value = e),
            onSuccess: () => {
                naming.value = false;
                name.value = '';
                errors.value = {};
            },
        },
    );
}

// Renaming and editing a saved block; texts that took it before keep what they have.
const editing = ref<{ id: string; name: string; body: string } | null>(null);

function edit({ id, name, body }: Block): void {
    errors.value = {};
    editing.value = { id, name, body };
}

function update(): void {
    const block = editing.value;
    if (!block || block.name.trim() === '' || block.body.trim() === '') {
        return;
    }
    router.put(
        TextBlockController.update.url(block.id),
        { name: block.name, body: block.body },
        {
            preserveScroll: true,
            onError: (e) => (errors.value = e),
            onSuccess: () => (editing.value = null),
        },
    );
}

function remove(id: string): void {
    router.delete(TextBlockController.destroy.url(id), {
        preserveScroll: true,
    });
}
</script>

<template>
    <div class="space-y-2 sm:col-span-2" :data-test="`blocks-${kind}`">
        <div class="flex flex-wrap items-end gap-2">
            <SelectField
                v-if="mine.length"
                v-model="chosen"
                :name="`block-${kind}`"
                :label="$t('invoices:blocks.insert')"
                :errors="{}"
                :options="[
                    { value: '', text: '' },
                    ...mine.map((b) => ({ value: b.id, text: b.name })),
                ]"
                @update:model-value="insert"
            />
            <Button
                type="button"
                variant="ghost"
                :disabled="text.trim() === ''"
                :data-test="`block-save-${kind}`"
                @click="naming = !naming"
                >{{ $t('invoices:blocks.save') }}</Button
            >
        </div>
        <!-- Enter saves the block: the field stands inside the form of the draft, which it must not submit. -->
        <div
            v-if="naming"
            class="flex flex-wrap items-end gap-2"
            @keydown.enter.prevent="name.trim() !== '' && save()"
            @keydown.esc.stop="naming = false"
        >
            <TextField
                v-model="name"
                :name="`name`"
                :maxlength="80"
                :label="$t('invoices:blocks.name')"
                :errors="errors"
            />
            <Button
                type="button"
                :disabled="name.trim() === ''"
                :data-test="`block-confirm-${kind}`"
                @click="save"
                >{{ $t('invoices:blocks.save') }}</Button
            >
        </div>
        <ul v-if="mine.length" class="flex flex-wrap gap-2 text-xs">
            <li
                v-for="b in mine"
                :key="b.id"
                class="inline-flex items-center gap-1 rounded-full border ps-3"
            >
                {{ b.name }}
                <button
                    type="button"
                    class="inline-flex size-10 items-center justify-center rounded-full"
                    :aria-label="`${$t('invoices:blocks.edit')}: ${b.name}`"
                    :data-test="`block-edit-${b.id}`"
                    @click="edit(b)"
                >
                    <Pencil class="size-3" aria-hidden="true" />
                </button>
                <button
                    type="button"
                    class="inline-flex size-10 items-center justify-center rounded-full"
                    :aria-label="$t('invoices:blocks.remove')"
                    :data-test="`block-remove-${b.id}`"
                    @click="remove(b.id)"
                >
                    <X class="size-3" aria-hidden="true" />
                </button>
            </li>
        </ul>
        <!-- Enter in the name saves the block and submits no form around it; in the text it is a new line. -->
        <div
            v-if="editing"
            class="grid gap-2 rounded-lg border p-3"
            @keydown.esc.stop="editing = null"
        >
            <div @keydown.enter.prevent="update">
                <TextField
                    v-model="editing.name"
                    name="name"
                    :maxlength="80"
                    :label="$t('invoices:blocks.name')"
                    :errors="errors"
                />
            </div>
            <TextareaField
                v-model="editing.body"
                :name="`block-body-${kind}`"
                :maxlength="5000"
                :label="$t('invoices:blocks.text')"
                :errors="{ [`block-body-${kind}`]: errors.body }"
            />
            <div class="flex flex-wrap gap-2">
                <Button
                    type="button"
                    :disabled="
                        editing.name.trim() === '' || editing.body.trim() === ''
                    "
                    data-test="block-update"
                    @click="update"
                    >{{ $t('invoices:save') }}</Button
                >
                <Button type="button" variant="ghost" @click="editing = null">{{
                    $t('core:common.cancel')
                }}</Button>
            </div>
        </div>
    </div>
</template>
