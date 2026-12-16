<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
// A task beside the list: what it is, the next step and the talk. The rest is on its own page.
import { Link, router, useForm } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import {
    Sheet,
    SheetContent,
    SheetDescription,
    SheetTitle,
} from '@/components/ui/sheet';
import { formatDateTime, formatDay } from '@/i18n/formats';
import IssueController from '@/actions/Modules/Work/Http/IssueController';
import type { Details } from '../types';
import TextArea from './TextArea.vue';

const props = defineProps<{ issue: Details | null }>();
const emit = defineEmits<{ close: [] }>();

// The last task stays while the panel slides out.
const shown = ref(props.issue);
watch(
    () => props.issue,
    (to, from) => {
        shown.value = to ?? shown.value;

        if (to?.id !== from?.id) {
            comment.reset();
            comment.clearErrors();
        }
    },
);

const comment = useForm({ body: '' });
const stay = { preserveScroll: true, preserveState: true };
const moving = ref(false);
const refused = ref('');

/** Not on the first step: Enter right after opening would move the task. */
function focusPanel(event: Event): void {
    event.preventDefault();
    (event.target as HTMLElement).focus();
}

/** Steps that ask for nothing; one that wants a comment or a value is taken on the task's page. */
const steps = computed(() =>
    (shown.value?.transitions ?? []).filter(
        (w) => !w.comment && w.missing.length === 0,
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
    <Sheet :open="issue !== null" @update:open="(o) => !o && emit('close')">
        <SheetContent
            v-if="shown"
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
                    class="inline-block text-sm font-medium text-link underline-offset-4 hover:underline"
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

            <dl class="grid grid-cols-3 gap-3 text-sm">
                <div>
                    <dt class="text-muted-foreground">
                        {{ $t('work:field.assignee') }}
                    </dt>
                    <dd>
                        <bdi>{{
                            shown.assignee?.name ?? $t('work:filter.nobody')
                        }}</bdi>
                    </dd>
                </div>
                <div>
                    <dt class="text-muted-foreground">
                        {{ $t('work:field.priority') }}
                    </dt>
                    <dd>{{ $t(`work:priority.${shown.priority}`) }}</dd>
                </div>
                <div v-if="shown.due_date">
                    <dt class="text-muted-foreground">
                        {{ $t('work:field.due_date') }}
                    </dt>
                    <dd>
                        <bdi>{{ formatDay(shown.due_date) }}</bdi>
                    </dd>
                </div>
            </dl>

            <p
                v-if="shown.description"
                class="break-words whitespace-pre-wrap"
                dir="auto"
            >
                {{ shown.description }}
            </p>

            <ul v-if="shown.checklist.length > 0" class="space-y-1 text-sm">
                <li v-for="c in shown.checklist" :key="c.id" class="flex gap-2">
                    <input
                        type="checkbox"
                        class="size-4"
                        :checked="c.done"
                        disabled
                        :aria-label="c.text"
                    />
                    <bdi :class="c.done ? 'line-through' : ''">{{
                        c.text
                    }}</bdi>
                </li>
            </ul>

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
