<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { nextTick, onBeforeUnmount, ref, useTemplateRef } from 'vue';
import TimesheetController from '@/actions/Modules/Timesheets/Http/TimesheetController';
import TextField from '@/components/TextField.vue';
import { Button } from '@/components/ui/button';
import type { Task } from '../rows';

const props = defineProps<{ from: string }>();
const emit = defineEmits<{ add: [task: Task & { work_package_id: string }] }>();

const open = ref(false);
const words = ref('');
const found = ref<(Task & { work_package_id: string })[] | null>(null);
const failed = ref(false);
const box = useTemplateRef<HTMLElement>('box');
let waiting: number | undefined;
let asked = 0;
onBeforeUnmount(() => window.clearTimeout(waiting));

async function search(): Promise<void> {
    const mine = ++asked;
    const response = await fetch(
        TimesheetController.tasks.url({
            query: { date: props.from, q: words.value },
        }),
        { credentials: 'same-origin', headers: { Accept: 'application/json' } },
    ).catch(() => null);
    const data = response?.ok
        ? ((await response.json()) as { data: typeof found.value }).data
        : [];

    // An answer to earlier words comes too late.
    if (mine === asked) {
        failed.value = !response?.ok;
        found.value = data;
    }
}

function show(): void {
    open.value = !open.value;

    if (open.value) {
        words.value = '';
        void search();
        void nextTick(() => box.value?.querySelector('input')?.focus());
    }
}

function onWords(): void {
    window.clearTimeout(waiting);
    waiting = window.setTimeout(() => void search(), 250);
}

function take(task: Task & { work_package_id: string }): void {
    emit('add', task);
    open.value = false;
    // The keyboard goes on where it came from.
    box.value?.querySelector('button')?.focus();
}
</script>

<template>
    <div ref="box" class="space-y-3">
        <Button
            variant="outline"
            :aria-expanded="open"
            data-test="add-task"
            @click="show"
            >{{ $t('timesheets:tasks.add') }}</Button
        >
        <div v-if="open" class="max-w-xl space-y-2 rounded-lg border p-3">
            <TextField
                v-model="words"
                name="task_words"
                :label="$t('timesheets:tasks.search')"
                :hint="$t('timesheets:tasks.mine')"
                :errors="{}"
                @update:model-value="onWords"
            />
            <div aria-live="polite">
                <ul v-if="found?.length" class="divide-y">
                    <li v-for="task in found" :key="task.id">
                        <button
                            type="button"
                            class="flex min-h-11 w-full items-center gap-2 px-1 text-start text-sm hover:bg-muted"
                            :data-test="`take-${task.key}`"
                            @click="take(task)"
                        >
                            <bdi class="font-medium">{{ task.key }}</bdi>
                            <bdi>{{ task.title }}</bdi>
                        </button>
                    </li>
                </ul>
                <p v-else-if="found" class="text-sm text-muted-foreground">
                    {{
                        $t(
                            failed
                                ? 'core:common.error_title'
                                : words.trim() === ''
                                  ? 'timesheets:tasks.none_open'
                                  : 'timesheets:tasks.none',
                        )
                    }}
                </p>
            </div>
        </div>
    </div>
</template>
