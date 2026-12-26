<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { router, useForm } from '@inertiajs/vue3';
import { Plus, Trash2 } from '@lucide/vue';
import { computed, ref } from 'vue';
import KickoffController from '@/actions/Modules/Projects/Http/KickoffController';
import FormDialog from '@/components/FormDialog.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { formatDate } from '@/i18n/formats';
import type { Kickoff } from '../types';

/** What must be settled at the start of a project; folded once it is done or closed (S-1805). */
const props = defineProps<{
    projectId: string;
    kickoff: Kickoff;
    canEdit: boolean;
}>();

const done = computed(
    () => props.kickoff.points.filter((p) => p.done_at !== null).length,
);
const settled = computed(
    () => props.kickoff.closed || done.value === props.kickoff.points.length,
);
const stay = { preserveScroll: true, preserveState: true };

function tick(id: string, on: boolean): void {
    router.put(
        KickoffController.tick.url({ project: props.projectId, point: id }),
        { done: on },
        stay,
    );
}

const editing = ref(false);
const form = useForm({ points: [] as { id: string | null; text: string }[] });

function edit(): void {
    form.points = props.kickoff.points.map(({ id, text }) => ({ id, text }));
    form.clearErrors();
    editing.value = true;
}

function save(): void {
    form.transform(({ points }) => ({
        points: points.filter((p) => p.text.trim() !== ''),
    })).put(KickoffController.update.url(props.projectId), {
        ...stay,
        onSuccess: () => (editing.value = false),
    });
}

const refusal = computed(() => Object.values(form.errors)[0]);
</script>

<template>
    <Button
        v-if="kickoff.points.length === 0 && canEdit"
        size="sm"
        variant="outline"
        data-test="kickoff-begin"
        @click="router.post(KickoffController.begin.url(projectId), {}, stay)"
        >{{ $t('projects:kickoff.begin') }}</Button
    >
    <details
        v-if="kickoff.points.length > 0"
        :key="String(settled)"
        :open="!settled"
        class="rounded-lg border p-4"
        data-test="kickoff"
    >
        <summary
            class="min-h-6 cursor-pointer font-medium pointer-coarse:py-2.5"
        >
            {{ $t('projects:kickoff.title') }}
            <span class="text-sm font-normal text-muted-foreground">{{
                $t('projects:kickoff.progress', {
                    done,
                    all: kickoff.points.length,
                })
            }}</span>
        </summary>
        <ul class="mt-3 space-y-1">
            <li
                v-for="point in kickoff.points"
                :key="point.id"
                class="flex flex-wrap items-center gap-x-3"
            >
                <label
                    class="flex min-h-9 items-center gap-3 pointer-coarse:min-h-11"
                >
                    <input
                        type="checkbox"
                        class="size-4 shrink-0 accent-primary"
                        :checked="point.done_at !== null"
                        :disabled="!canEdit"
                        data-test="kickoff-point"
                        @change="
                            tick(
                                point.id,
                                ($event.target as HTMLInputElement).checked,
                            )
                        "
                    />
                    <span dir="auto">{{ point.text }}</span>
                </label>
                <span
                    v-if="point.done_at"
                    class="text-sm text-muted-foreground"
                    >{{
                        $t('projects:kickoff.done', {
                            name: point.done_by ?? '',
                            date: formatDate(point.done_at),
                        })
                    }}</span
                >
            </li>
        </ul>
        <div v-if="canEdit" class="mt-3 flex flex-wrap gap-2">
            <Button
                size="sm"
                variant="outline"
                data-test="kickoff-edit"
                @click="edit"
                >{{ $t('projects:kickoff.edit') }}</Button
            >
            <Button
                v-if="kickoff.closed || done < kickoff.points.length"
                size="sm"
                variant="ghost"
                data-test="kickoff-close"
                @click="
                    router.put(
                        KickoffController.close.url(projectId),
                        { closed: !kickoff.closed },
                        stay,
                    )
                "
                >{{
                    $t(
                        kickoff.closed
                            ? 'projects:kickoff.reopen'
                            : 'projects:kickoff.close',
                    )
                }}</Button
            >
        </div>
    </details>

    <FormDialog
        v-model:open="editing"
        :title="$t('projects:kickoff.edit')"
        :description="$t('projects:kickoff.edit_hint')"
        :save="$t('projects:save')"
        :processing="form.processing"
        @submit="save"
    >
        <ul class="space-y-2">
            <li
                v-for="(point, i) in form.points"
                :key="point.id ?? `new-${i}`"
                class="flex items-center gap-2"
            >
                <Input
                    v-model="point.text"
                    :maxlength="191"
                    :aria-label="
                        $t('projects:kickoff.point', { number: i + 1 })
                    "
                    dir="auto"
                    data-test="kickoff-text"
                />
                <Button
                    type="button"
                    size="icon"
                    variant="ghost"
                    :aria-label="
                        $t('projects:kickoff.remove', { text: point.text })
                    "
                    @click="form.points.splice(i, 1)"
                    ><Trash2 class="size-4"
                /></Button>
            </li>
        </ul>
        <Button
            v-if="form.points.length < 30"
            type="button"
            size="sm"
            variant="outline"
            data-test="kickoff-add"
            @click="form.points.push({ id: null, text: '' })"
        >
            <Plus class="size-4" />{{ $t('projects:kickoff.add') }}
        </Button>
        <InputError :message="refusal" />
    </FormDialog>
</template>
