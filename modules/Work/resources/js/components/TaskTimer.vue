<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import IssueController from '@/actions/Modules/Work/Http/IssueController';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { formatHours } from '@/lib/hours';
import type { Details } from '../types';

/** S-1756: the one timer of the person, started and stopped on a task. */
const props = defineProps<{
    issue: Details;
    /** The job role chosen beside it, where there is a choice. */
    role?: string;
}>();

const start = useForm({ job_role_id: '' });
const stop = useForm({ description: '' });
const timer = computed(() => props.issue.time.timer);
const refused = computed(
    () => Object.values({ ...start.errors, ...stop.errors })[0],
);
const now = ref(Date.now());
let tick: number | undefined;

onMounted(
    () => (tick = window.setInterval(() => (now.value = Date.now()), 10_000)),
);
onBeforeUnmount(() => window.clearInterval(tick));

const elapsed = computed(() =>
    formatHours(
        Math.max(
            0,
            Math.floor(
                (now.value - Date.parse(timer.value?.started_at ?? '')) /
                    60_000,
            ),
        ),
    ),
);

const stay = { preserveScroll: true, preserveState: true };

function begin(): void {
    stop.clearErrors();
    start
        .transform(() => ({ job_role_id: props.role || null }))
        .post(IssueController.startTimer.url(props.issue.id), {
            ...stay,
            onSuccess: () => (now.value = Date.now()),
        });
}

function end(): void {
    start.clearErrors();
    stop.post(IssueController.stopTimer.url(props.issue.id), {
        ...stay,
        onSuccess: () => stop.reset(),
    });
}
</script>

<template>
    <div class="space-y-2" data-test="task-timer">
        <form
            v-if="timer?.here"
            class="flex flex-wrap items-center gap-2"
            @submit.prevent="end"
        >
            <span
                class="text-lg tabular-nums"
                role="timer"
                :aria-label="$t('work:time.timer_running')"
                >{{ elapsed }}</span
            >
            <Input
                v-model="stop.description"
                class="min-w-40 flex-1"
                dir="auto"
                name="timer_note"
                maxlength="500"
                :placeholder="$t('work:time.timer_note')"
                :aria-label="$t('work:time.timer_note')"
            />
            <Button
                type="submit"
                :disabled="stop.processing"
                data-test="task-timer-stop"
                >{{ $t('work:time.timer_stop') }}</Button
            >
        </form>
        <template v-else>
            <Button
                type="button"
                variant="outline"
                :disabled="start.processing"
                data-test="task-timer-start"
                @click="begin"
                >{{ $t('work:time.timer_start') }}</Button
            >
            <p v-if="timer" class="text-sm text-muted-foreground">
                {{ $t('work:time.timer_elsewhere') }}
            </p>
        </template>
        <InputError :message="refused" />
    </div>
</template>
