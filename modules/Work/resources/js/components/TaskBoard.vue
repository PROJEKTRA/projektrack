<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { Link, router } from '@inertiajs/vue3';
import { ref, useId } from 'vue';
import { toast } from 'vue-sonner';
import IssueController from '@/actions/Modules/Work/Http/IssueController';
import { formatDay } from '@/i18n/formats';
import { t } from '@/i18n/strings';
import { late } from '../board';
import type { Row } from '../types';

/*
 * What was searched for, in three columns by where it stands (BL-091): the
 * tasks of one person, or of many projects. Each workflow keeps its own
 * statuses, so a card offers only the steps its own one has.
 */
const props = defineProps<{
    rows: Row[];
    /** Per task, the status it gets in another column, where the person may move it there. */
    moves: Record<string, Partial<Record<Category, string>>>;
}>();

type Category = 'todo' | 'in_progress' | 'done';
const COLUMNS: Category[] = ['todo', 'in_progress', 'done'];

const uid = useId();
const today = new Date().toLocaleDateString('sv');
const dragged = ref<Row | null>(null);
const over = ref<Category | null>(null);

const of = (column: Category) =>
    props.rows.filter((r) => r.category === column);

function move(card: Row, column: Category): void {
    const status = props.moves[card.id]?.[column];

    if (card.category === column) {
        return;
    }

    if (!status) {
        toast.error(t('work:errors.no_way'));

        return;
    }

    router.post(
        IssueController.move.url(card.id),
        { status },
        {
            preserveScroll: true,
            preserveState: true,
            onError: (errors) =>
                toast.error(
                    Object.values(errors)[0] ?? t('work:errors.no_way'),
                ),
        },
    );
}

function drop(column: Category): void {
    const card = dragged.value;
    dragged.value = null;
    over.value = null;

    if (card) {
        move(card, column);
    }
}

function chosen(card: Row, event: Event): void {
    const select = event.target as HTMLSelectElement;
    const column = select.value as Category | '';
    select.value = '';

    if (column) {
        move(card, column);
    }
}
</script>

<template>
    <div class="flex gap-3 overflow-x-auto pb-2" data-test="task-board">
        <section
            v-for="column in COLUMNS"
            :key="column"
            class="w-72 shrink-0 rounded-lg border bg-muted/40 p-2 lg:w-auto lg:flex-1"
            :class="over === column ? 'ring-2 ring-ring' : ''"
            :aria-labelledby="`${uid}-${column}`"
            :data-test="`board-${column}`"
            @dragover.prevent="over = column"
            @dragleave="over = null"
            @drop.prevent="drop(column)"
        >
            <h2
                :id="`${uid}-${column}`"
                class="flex justify-between gap-2 px-1 pb-2 text-sm font-medium"
            >
                <span>{{ $t(`work:category.${column}`) }}</span>
                <span class="font-normal text-muted-foreground tabular-nums">{{
                    of(column).length
                }}</span>
            </h2>
            <ul class="space-y-2">
                <li
                    v-for="c in of(column)"
                    :key="c.id"
                    class="space-y-2 rounded-md border bg-card p-3 text-sm"
                    :draggable="!!moves[c.id]"
                    data-test="card"
                    @dragstart="dragged = c"
                    @dragend="dragged = null"
                >
                    <Link
                        class="font-medium break-words underline-offset-4 hover:underline"
                        :href="IssueController.show.url(c.id)"
                        draggable="false"
                        ><bdi>{{ c.title }}</bdi></Link
                    >
                    <p
                        class="flex flex-wrap items-center gap-x-2 gap-y-1 text-muted-foreground"
                    >
                        <bdi>{{ c.key }}</bdi>
                        <bdi>{{ c.project }}</bdi>
                        <bdi>{{ c.status_name }}</bdi>
                        <span v-if="c.checks">{{
                            $t('work:board.checks', c.checks)
                        }}</span>
                        <span
                            v-if="c.due_date"
                            class="inline-flex gap-1"
                            :class="
                                late(c, today)
                                    ? 'font-medium text-destructive'
                                    : ''
                            "
                            ><bdi>{{ formatDay(c.due_date) }}</bdi>
                            <template v-if="late(c, today)">{{
                                $t('work:board.late')
                            }}</template></span
                        >
                    </p>
                    <p v-if="c.assignee">
                        <bdi>{{ c.assignee.name }}</bdi>
                    </p>
                    <template v-if="moves[c.id]">
                        <label class="sr-only" :for="`${uid}-${c.id}`">{{
                            $t('work:board.move', { key: c.key })
                        }}</label>
                        <select
                            :id="`${uid}-${c.id}`"
                            class="h-7 w-full rounded-input border border-input bg-transparent px-2 text-xs"
                            data-test="move"
                            @change="chosen(c, $event)"
                        >
                            <option value="">
                                {{ $t('work:board.move_to') }}
                            </option>
                            <option
                                v-for="x in COLUMNS.filter(
                                    (x) => moves[c.id][x],
                                )"
                                :key="x"
                                :value="x"
                            >
                                {{ $t(`work:category.${x}`) }}
                            </option>
                        </select>
                    </template>
                </li>
            </ul>
        </section>
    </div>
</template>
