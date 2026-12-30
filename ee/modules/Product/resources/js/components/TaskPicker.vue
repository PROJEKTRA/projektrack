<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    Proprietary. Not part of the Community Edition.
-->
<script setup lang="ts">
import { onBeforeUnmount, ref, watch } from 'vue';
import ProductController from '@/actions/Modules/Product/Http/ProductController';
import InputError from '@/components/InputError.vue';
import { Badge } from '@/components/ui/badge';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import type { Task } from '../types';

/** Finds tasks and epics of a product and gives those that were ticked. */
const props = defineProps<{
    productId: string;
    error?: string;
    /** What stands there already and is not offered again. */
    without?: string[];
    /** A word beside a task, for example where it is now. */
    note?: (task: Task) => string | null;
}>();
const chosen = defineModel<string[]>({ required: true });

const words = ref('');
const found = ref<Task[]>([]);
const kept = ref<Task[]>([]);
const ready = ref(false);
let turn = 0;
let timer: ReturnType<typeof setTimeout> | undefined;

async function find(): Promise<void> {
    const mine = ++turn;
    const response = await fetch(
        ProductController.find.url(props.productId, {
            query: { q: words.value },
        }),
        { headers: { Accept: 'application/json' } },
    );

    // An answer to older words comes too late.
    if (mine === turn && response.ok) {
        const tasks = ((await response.json()) as { tasks: Task[] }).tasks;
        kept.value = [...kept.value, ...found.value].filter((task) =>
            chosen.value.includes(task.id),
        );
        found.value = tasks.filter(
            (task) =>
                !props.without?.includes(task.id) &&
                !kept.value.some((k) => k.id === task.id),
        );
        ready.value = true;
    }
}

watch(
    words,
    () => {
        clearTimeout(timer);
        timer = setTimeout(() => void find(), 250);
    },
    { immediate: true },
);
onBeforeUnmount(() => clearTimeout(timer));
</script>

<template>
    <div class="grid gap-2">
        <Label for="find-task">{{ $t('product:tasks.find') }}</Label>
        <Input
            id="find-task"
            v-model="words"
            type="search"
            autocomplete="off"
            dir="auto"
        />
        <div
            class="grid max-h-72 min-h-24 content-start overflow-y-auto rounded-md border"
        >
            <label
                v-for="task in [...kept, ...found]"
                :key="task.id"
                class="flex items-start gap-3 border-b px-3 py-2 text-sm last:border-b-0 hover:bg-muted/50"
            >
                <input
                    v-model="chosen"
                    type="checkbox"
                    class="mt-0.5 size-4 shrink-0"
                    :value="task.id"
                />
                <span class="min-w-0 flex-1">
                    <bdi class="text-muted-foreground">{{ task.key }}</bdi>
                    <span class="ms-2"
                        ><bdi>{{ task.title }}</bdi></span
                    >
                    <span class="block text-xs text-muted-foreground"
                        ><bdi>{{ task.project }}</bdi> · {{ task.status_name
                        }}<template v-if="note?.(task)">
                            · <bdi>{{ note(task) }}</bdi></template
                        ></span
                    >
                </span>
                <Badge v-if="task.level === 1" variant="secondary">{{
                    task.type
                }}</Badge>
            </label>
            <p
                v-if="ready && kept.length + found.length === 0"
                class="p-3 text-sm text-muted-foreground"
            >
                {{ $t('product:tasks.none_found') }}
            </p>
        </div>
        <p class="text-sm text-muted-foreground" aria-live="polite">
            {{ $t('product:tasks.chosen', { n: chosen.length }) }}
        </p>
        <InputError :message="error" />
    </div>
</template>
