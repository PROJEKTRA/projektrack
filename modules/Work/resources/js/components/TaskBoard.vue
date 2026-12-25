<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { Link, router } from '@inertiajs/vue3';
import { computed, ref, useId } from 'vue';
import { toast } from 'vue-sonner';
import IssueController from '@/actions/Modules/Work/Http/IssueController';
import MoveMenu from '@/components/MoveMenu.vue';
import { formatDay, formatPlain } from '@/i18n/formats';
import { t } from '@/i18n/strings';
import { useTouchDrag } from '@/lib/touch';
import { late } from '../board';
import { groupKey, groupOf } from '../display';
import type { Row } from '../types';

/*
 * What was searched for, in three columns by where it stands (BL-091): the
 * tasks of one person, or of many projects. Each workflow keeps its own
 * statuses, so a card offers only the steps its own one has. Sorted by project,
 * priority or person, each of them has a row of its own.
 */
const props = defineProps<{
    rows: Row[];
    /** Per task, the status it gets in another column, where the person may move it there. */
    moves: Record<string, Partial<Record<Category, string>>>;
    /** The day where the company works (Y-m-d). */
    today: string;
    sort?: string;
}>();

type Category = 'todo' | 'in_progress' | 'done';
const COLUMNS: Category[] = ['todo', 'in_progress', 'done'];

const uid = useId();
const dragged = ref<Row | null>(null);
/** The row and column a card is over, as "row:column". */
const over = ref<string | null>(null);

// By status the columns say it already.
const lanes = computed(() => {
    const found = new Map<string, { id: string; name: string; rows: Row[] }>();
    const by = props.sort === 'status' ? '' : props.sort;

    for (const r of props.rows) {
        const id = groupKey(by, r);
        const lane = found.get(id) ?? { id, name: groupOf(by, r), rows: [] };
        lane.rows.push(r);
        found.set(id, lane);
    }

    return [...found.values()];
});
const columnOf = (cell: string) => cell.split(':')[1] as Category;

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

// The same with a finger: press and hold a card, then drag it.
const touch = useTouchDrag({
    start: (id) =>
        (dragged.value = props.rows.find((r) => r.id === id) ?? null),
    over: (cell) => (over.value = cell),
    drop: (cell) => {
        if (cell) {
            drop(columnOf(cell));
        } else {
            dragged.value = null;
        }
    },
});
</script>

<template>
    <div class="space-y-5" data-test="task-board">
        <div v-for="(lane, n) in lanes" :key="lane.id" class="space-y-2">
            <h2 v-if="lane.name" class="font-medium" data-test="lane">
                <bdi>{{ lane.name }}</bdi>
            </h2>
            <div class="flex gap-3 overflow-x-auto pb-2">
                <section
                    v-for="column in COLUMNS"
                    :key="column"
                    class="w-72 shrink-0 rounded-lg border bg-muted/40 p-2 md:w-auto md:min-w-52 md:flex-1"
                    :class="over === `${n}:${column}` ? 'ring-2 ring-ring' : ''"
                    :aria-labelledby="`${uid}-${n}-${column}`"
                    :data-test="`board-${column}`"
                    :data-cell="`${n}:${column}`"
                    @dragover.prevent="over = `${n}:${column}`"
                    @dragleave="over = null"
                    @drop.prevent="drop(column)"
                >
                    <component
                        :is="lane.name ? 'h3' : 'h2'"
                        :id="`${uid}-${n}-${column}`"
                        class="flex justify-between gap-2 px-1 pb-2 text-sm font-medium"
                    >
                        <span>{{ $t(`work:category.${column}`) }}</span>
                        <span
                            class="font-normal text-muted-foreground tabular-nums"
                            >{{
                                formatPlain(
                                    lane.rows.filter(
                                        (r) => r.category === column,
                                    ).length,
                                )
                            }}</span
                        >
                    </component>
                    <ul class="space-y-2">
                        <li
                            v-for="c in lane.rows.filter(
                                (r) => r.category === column,
                            )"
                            :key="c.id"
                            class="space-y-2 rounded-md border bg-card p-3 text-sm"
                            :class="[
                                moves[c.id]
                                    ? 'pointer-coarse:select-none pointer-coarse:[-webkit-touch-callout:none]'
                                    : '',
                                dragged?.id === c.id
                                    ? 'opacity-60 ring-2 ring-ring'
                                    : '',
                            ]"
                            :draggable="!!moves[c.id]"
                            :data-card="c.id"
                            data-test="card"
                            @dragstart="
                                touch.holding()
                                    ? $event.preventDefault()
                                    : (dragged = c)
                            "
                            @dragend="dragged = null"
                            @touchstart.passive="
                                moves[c.id] && touch.begin($event, c.id)
                            "
                            @touchmove="touch.move($event)"
                            @touchend="touch.end($event)"
                            @touchcancel="
                                touch.cancel();
                                dragged = null;
                            "
                            @contextmenu="
                                touch.holding() && $event.preventDefault()
                            "
                        >
                            <Link
                                class="font-medium break-words underline-offset-4 hover:underline"
                                :href="IssueController.show.url(c.id)"
                                :data-peek="c.id"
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
                            <MoveMenu
                                v-if="moves[c.id]"
                                :text="$t('work:board.move_to')"
                                :label="$t('work:board.move', { key: c.key })"
                                :options="
                                    COLUMNS.filter((x) => moves[c.id][x]).map(
                                        (x) => ({
                                            value: x,
                                            text: $t(`work:category.${x}`),
                                        }),
                                    )
                                "
                                @choose="move(c, $event as Category)"
                            />
                        </li>
                    </ul>
                </section>
            </div>
        </div>
    </div>
</template>
