<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
// A task beside the list: what it is, the next step and the talk. The rest is on its own page.
import { Link, router, useForm } from '@inertiajs/vue3';
import { Square, SquareCheck } from '@lucide/vue';
import { computed, nextTick, ref, watch } from 'vue';
import InputError from '@/components/InputError.vue';
import SelectField from '@/components/SelectField.vue';
import TextField from '@/components/TextField.vue';
import { Button } from '@/components/ui/button';
import {
    Sheet,
    SheetContent,
    SheetDescription,
    SheetTitle,
} from '@/components/ui/sheet';
import { formatDateTime, formatDay } from '@/i18n/formats';
import IssueController from '@/actions/Modules/Work/Http/IssueController';
import type { Opened, Row } from '../types';
import TaskTimer from './TaskTimer.vue';
import TextArea from './TextArea.vue';
import { choiceName } from '../people';

/**
 * `pending` is the task that was just chosen in the list: the panel opens with its key and
 * title at once, while the rest is on its way from the server.
 */
const props = defineProps<{ issue: Opened | null; pending?: Row | null }>();
const emit = defineEmits<{ close: [] }>();

// The panel follows the choice at once; the address and the server catch up.
const visible = ref(props.issue !== null || props.pending != null);
watch(
    [() => props.issue?.id ?? null, () => props.pending?.id ?? null],
    ([task, wait]) => (visible.value = task !== null || wait !== null),
);
const loading = computed(
    () => props.pending != null && props.pending.id !== props.issue?.id,
);

function onOpen(open: boolean): void {
    if (!open) {
        visible.value = false;
        emit('close');
    }
}

// The last task stays while the panel slides out.
const shown = ref(props.issue);
watch(
    () => props.issue,
    (to, from) => {
        shown.value = to ?? shown.value;

        if (to?.id !== from?.id) {
            comment.reset();
            comment.clearErrors();
            unsaved.value = '';
        }
        // Also an empty date: the one of the task before must not stay in the field.
        if (to && (to.id !== from?.id || to.due_date !== from?.due_date)) {
            due.value = to.due_date ?? '';
        }
    },
);

const comment = useForm({ body: '' });
const stay = { preserveScroll: true, preserveState: true };
const moving = ref(false);
const refused = ref('');
const unsaved = ref('');
const due = ref(props.issue?.due_date ?? '');

/** Who was given the task stays on the list, even when they have left the project since. */
const people = computed(() => {
    const now = shown.value?.assignee;
    const all = shown.value?.people ?? [];

    return now && !all.some((p) => p.id === now.id) ? [now, ...all] : all;
});

type Values = Record<string, string | null>;

let saving = false;
let waiting: Values = {};

/**
 * One value of the task, saved on its own; a change by somebody else in between is not
 * written over. What is chosen while a save is on its way follows it, with the new version.
 */
function keep(values: Values): void {
    if (saving) {
        waiting = { ...waiting, ...values };

        return;
    }

    const task = shown.value!;
    const stored: Values = {
        assignee_id: task.assignee?.id ?? null,
        priority: task.priority,
        due_date: task.due_date,
    };
    const changed = Object.entries(values).filter(
        ([key, value]) => value !== stored[key],
    );

    if (changed.length === 0) {
        return;
    }

    unsaved.value = '';
    saving = true;
    router.patch(
        IssueController.update.url(task.id),
        { ...Object.fromEntries(changed), version: task.version },
        {
            ...stay,
            onError: (e) => {
                waiting = {};
                unsaved.value = Object.values(e)[0] ?? '';
                // The typed date goes back to the stored one.
                due.value = task.due_date ?? '';
            },
            onFinish: () => {
                const next = waiting;
                waiting = {};
                saving = false;

                if (shown.value?.id === task.id) {
                    void nextTick(() => keep(next));
                }
            },
        },
    );
}

/** A typed date is complete only when the field is left or Enter is pressed. */
function keepDue(event: Event): void {
    // A day that was not understood takes no date away.
    if (
        (event.target as HTMLInputElement).validity?.valid !== false &&
        due.value !== (shown.value?.due_date ?? '')
    ) {
        keep({ due_date: due.value || null });
    }
}

/** Not on the first step: Enter right after opening would move the task. */
function focusPanel(event: Event): void {
    event.preventDefault();
    (event.target as HTMLElement).focus();
}

/** Steps that ask for nothing; one that wants a comment or a value is taken on the task's page. */
const steps = computed(() =>
    (shown.value?.transitions ?? []).filter(
        (w) => !w.comment && !w.approval && w.missing.length === 0,
    ),
);

function go(transition: string): void {
    refused.value = '';
    router.post(
        IssueController.move.url(shown.value!.id),
        { transition },
        {
            ...stay,
            onStart: () => (moving.value = true),
            onFinish: () => (moving.value = false),
            onError: (e) => (refused.value = Object.values(e)[0] ?? ''),
        },
    );
}

function say(): void {
    comment.post(IssueController.comment.url(shown.value!.id), {
        ...stay,
        onSuccess: () => comment.reset(),
    });
}
</script>

<template>
    <Sheet :open="visible" @update:open="onOpen">
        <SheetContent
            v-if="pending && loading"
            class="w-full gap-5 overflow-y-auto p-6 sm:max-w-xl"
            data-test="task-panel"
            tabindex="-1"
            aria-busy="true"
            @open-auto-focus="focusPanel"
        >
            <header class="space-y-1 pe-8">
                <SheetDescription
                    ><bdi>{{ pending.key }}</bdi> ·
                    <bdi>{{ pending.project }}</bdi></SheetDescription
                >
                <SheetTitle class="text-xl font-semibold break-words"
                    ><bdi>{{ pending.title }}</bdi></SheetTitle
                >
            </header>
            <p
                class="text-sm text-muted-foreground"
                role="status"
                data-test="task-panel-loading"
            >
                {{ $t('work:panel.loading') }}
            </p>
        </SheetContent>
        <SheetContent
            v-else-if="shown"
            class="w-full gap-5 overflow-y-auto p-6 sm:max-w-xl"
            data-test="task-panel"
            tabindex="-1"
            @open-auto-focus="focusPanel"
        >
            <header class="space-y-1 pe-8">
                <SheetDescription
                    ><bdi>{{ shown.key }}</bdi> · <bdi>{{ shown.type }}</bdi> ·
                    <bdi>{{ shown.project }}</bdi></SheetDescription
                >
                <SheetTitle class="text-xl font-semibold break-words"
                    ><bdi>{{ shown.title }}</bdi></SheetTitle
                >
                <Link
                    class="inline-block text-sm font-medium text-link underline-offset-4 hover:underline pointer-coarse:py-1"
                    :href="IssueController.show.url(shown.id)"
                    >{{ $t('work:panel.open') }}</Link
                >
            </header>

            <div class="flex flex-wrap items-center gap-2">
                <span class="text-sm text-muted-foreground">{{
                    $t('work:field.status')
                }}</span>
                <span
                    class="rounded-full bg-accent px-3 py-1 text-sm font-medium text-accent-foreground"
                    ><bdi>{{ shown.status_name }}</bdi></span
                >
                <span
                    v-if="steps.length > 0"
                    class="basis-full text-sm text-muted-foreground"
                    >{{ $t('work:panel.move') }}</span
                >
                <Button
                    v-for="w in steps"
                    :key="w.key"
                    size="sm"
                    variant="outline"
                    :disabled="moving"
                    @click="go(w.key)"
                    ><bdi>{{ w.name }}</bdi></Button
                >
                <p
                    v-if="steps.length < shown.transitions.length"
                    class="basis-full text-sm text-muted-foreground"
                >
                    {{ $t('work:panel.more') }}
                </p>
                <InputError :message="refused" />
            </div>

            <div class="grid gap-3 text-sm sm:grid-cols-3">
                <SelectField
                    v-if="shown.may.assign"
                    :model-value="shown.assignee?.id ?? ''"
                    name="assignee"
                    :label="$t('work:field.assignee')"
                    :errors="{}"
                    :options="[
                        { value: '', text: $t('work:filter.nobody') },
                        ...people.map((p) => ({
                            value: p.id,
                            text: choiceName(p),
                        })),
                    ]"
                    @update:model-value="keep({ assignee_id: $event || null })"
                />
                <div v-else>
                    <p class="text-muted-foreground">
                        {{ $t('work:field.assignee') }}
                    </p>
                    <p>
                        <bdi>{{
                            shown.assignee?.name ?? $t('work:filter.nobody')
                        }}</bdi>
                    </p>
                </div>
                <template v-if="shown.may.edit">
                    <SelectField
                        :model-value="shown.priority"
                        name="priority"
                        :label="$t('work:field.priority')"
                        :errors="{}"
                        :options="
                            shown.priorities.map((p) => ({
                                value: p,
                                text: $t(`work:priority.${p}`),
                            }))
                        "
                        @update:model-value="keep({ priority: $event })"
                    />
                    <TextField
                        v-model="due"
                        name="due_date"
                        type="date"
                        :label="$t('work:field.due_date')"
                        :errors="{}"
                        @focusout="keepDue"
                        @keydown.enter="keepDue"
                    />
                </template>
                <template v-else>
                    <div>
                        <p class="text-muted-foreground">
                            {{ $t('work:field.priority') }}
                        </p>
                        <p>{{ $t(`work:priority.${shown.priority}`) }}</p>
                    </div>
                    <div v-if="shown.due_date">
                        <p class="text-muted-foreground">
                            {{ $t('work:field.due_date') }}
                        </p>
                        <p>
                            <bdi>{{ formatDay(shown.due_date) }}</bdi>
                        </p>
                    </div>
                </template>
                <InputError class="sm:col-span-3" :message="unsaved" />
            </div>

            <p
                v-if="shown.description"
                class="break-words whitespace-pre-wrap"
                dir="auto"
            >
                {{ shown.description }}
            </p>

            <ul v-if="shown.checklist.length > 0" class="space-y-1 text-sm">
                <li v-for="c in shown.checklist" :key="c.id" class="flex gap-2">
                    <component
                        :is="c.done ? SquareCheck : Square"
                        class="mt-0.5 size-4 shrink-0 text-muted-foreground"
                        role="img"
                        :aria-label="
                            c.done
                                ? $t('work:panel.check_done')
                                : $t('work:panel.check_open')
                        "
                    />
                    <bdi :class="c.done ? 'line-through' : ''">{{
                        c.text
                    }}</bdi>
                </li>
            </ul>

            <TaskTimer v-if="shown.time.book" :key="shown.id" :issue="shown" />

            <section class="space-y-3">
                <h3 class="font-medium">{{ $t('work:comments') }}</h3>
                <article
                    v-for="c in shown.comments"
                    :key="c.id"
                    class="rounded-card bg-muted p-3 text-sm dark:bg-accent"
                >
                    <header class="mb-1 flex flex-wrap gap-2">
                        <bdi class="font-medium">{{ c.author }}</bdi>
                        <bdi class="text-muted-foreground">{{
                            formatDateTime(c.at)
                        }}</bdi>
                        <bdi v-if="c.rule" class="text-muted-foreground">{{
                            $t('work:by_rule', { rule: c.rule })
                        }}</bdi>
                    </header>
                    <p class="break-words whitespace-pre-wrap" dir="auto">
                        {{ c.body }}
                    </p>
                </article>
                <form
                    v-if="shown.may.comment"
                    class="space-y-2"
                    @submit.prevent="say"
                >
                    <TextArea
                        v-model="comment.body"
                        name="body"
                        :people="shown?.people"
                        :label="$t('work:comment_hint')"
                        :error="comment.errors.body"
                        :maxlength="10000"
                        :rows="3"
                        required
                    />
                    <Button type="submit" :disabled="comment.processing">{{
                        $t('work:comment_send')
                    }}</Button>
                </form>
            </section>
        </SheetContent>
    </Sheet>
</template>
