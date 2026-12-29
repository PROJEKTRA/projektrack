<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
// The keys that work everywhere and those of this page: "?" on every page, and the menu of the help (S-1814).
import { usePage } from '@inertiajs/vue3';
import { useEventListener } from '@vueuse/core';
import { computed } from 'vue';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import {
    isFree,
    keysOpen,
    pageKeys,
    shortcutsOff,
    switchShortcuts,
} from '@/lib/shortcuts';
import type { KeyNote } from '@/lib/shortcuts';

const everywhere = computed((): KeyNote[] => [
    { keys: ['?'], text: 'core:keys.help' },
    { keys: ['Ctrl', 'K'], text: 'core:keys.search' },
    // Only where AI is set up for it and the person may use it (S-1861).
    ...(usePage().props.commandWindow
        ? [{ keys: ['Ctrl', 'J'], text: 'core:keys.assistant' }]
        : []),
    { keys: ['Ctrl', 'B'], text: 'core:keys.menu' },
    { keys: ['Esc'], text: 'core:keys.close' },
]);

// Also when the single keys are switched off: here they are switched on again.
useEventListener('keydown', (event: KeyboardEvent) => {
    if (event.key === '?' && isFree(event)) {
        event.preventDefault();
        keysOpen.value = true;
    }
});
</script>

<template>
    <Dialog v-model:open="keysOpen">
        <DialogContent class="max-h-[85vh] overflow-y-auto" data-test="keys">
            <DialogHeader>
                <DialogTitle>{{ $t('core:keys.title') }}</DialogTitle>
                <DialogDescription>{{
                    $t('core:keys.description')
                }}</DialogDescription>
            </DialogHeader>
            <template
                v-for="group in [
                    { title: 'core:keys.page', keys: pageKeys },
                    { title: 'core:keys.everywhere', keys: everywhere },
                ]"
                :key="group.title"
            >
                <section v-if="group.keys.length > 0" class="space-y-2">
                    <h3 class="text-sm font-medium">{{ $t(group.title) }}</h3>
                    <dl class="space-y-2 text-sm">
                        <div
                            v-for="note in group.keys"
                            :key="note.text"
                            class="flex items-center gap-3"
                        >
                            <dt class="flex min-w-24 shrink-0 gap-1" dir="ltr">
                                <kbd
                                    v-for="k in note.keys"
                                    :key="k"
                                    class="inline-block min-w-7 rounded border bg-muted px-1.5 py-0.5 text-center font-mono"
                                    >{{ k }}</kbd
                                >
                            </dt>
                            <dd>{{ $t(note.text) }}</dd>
                        </div>
                    </dl>
                </section>
            </template>
            <label class="flex items-center gap-2 text-sm">
                <input
                    type="checkbox"
                    class="size-4"
                    :checked="!shortcutsOff"
                    @change="
                        switchShortcuts(
                            !($event.target as HTMLInputElement).checked,
                        )
                    "
                />
                {{ $t('core:keys.on') }}
            </label>
        </DialogContent>
    </Dialog>
</template>
