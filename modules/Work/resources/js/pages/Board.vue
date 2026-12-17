<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
// i18n-icon-ok: both are mirror symmetrical, two arrows that open or close a column
import {
    ChevronDown,
    ChevronRight,
    ChevronsLeftRight,
    ChevronsRightLeft,
} from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import { toast } from 'vue-sonner';
import BoardController from '@/actions/Modules/Work/Http/BoardController';
import IssueController from '@/actions/Modules/Work/Http/IssueController';
import EmptyState from '@/components/EmptyState.vue';
import FormDialog from '@/components/FormDialog.vue';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import MoveMenu from '@/components/MoveMenu.vue';
import SelectField from '@/components/SelectField.vue';
import TextField from '@/components/TextField.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { formatDay } from '@/i18n/formats';
import { t } from '@/i18n/strings';
import { formatHours } from '@/lib/hours';
import {
    edge,
    idleDays,
    inColumn,
    laneChange,
    lanes,
    late,
    NO_QUICK,
    ownRow,
    quick,
    statusIn,
} from '../board';
import { useBoardDisplay } from '../display';
import { useTouchDrag } from '@/lib/touch';
import BoardToolbar from '../components/BoardToolbar.vue';
import QuickAdd from '../components/QuickAdd.vue';
import ShortcutHelp from '../components/ShortcutHelp.vue';
import { useShortcuts } from '../shortcuts';
import ProjectTabs from '../components/ProjectTabs.vue';
import TaskDialog from '../components/TaskDialog.vue';
import type { Column, Named, Options, Project, Row, Sprint } from '../types';

const props = defineProps<{
    project: Project;
    /** The day where the company works (Y-m-d). */
    today: string;
    timeZone: string;
    board: {
        kind: 'kanban' | 'scrum';
        columns: Column[];
        cards: Row[];
        parents: Named[];
        sprint: Sprint | null;
        done_days: number;
        view: Record<string, unknown> | null;
        may: {
            move: boolean;
            rank: boolean;
            assign: boolean;
            manage: boolean;
            create: boolean;
        };
    };
    options: Options;
    statuses: {
        id: string;
        name: string;
        category: string;
        workflow: string;
    }[];
}>();

defineOptions({
    layout: (page: { project: Project }) => ({
        breadcrumbs: [
            { title: t('work:title'), href: IssueController.index() },
            {
                title: page.project.name,
                href: BoardController.board(page.project.id),
            },
        ],
    }),
});

const { view, follow, collapse, folded } = useBoardDisplay(
    `${(usePage().props.auth as { user?: { id: string } })?.user?.id ?? ''}.${props.project.id}`,
    () => JSON.stringify(props.board.view),
);

function share(shared: boolean): void {
    const { fields, compact, wide, colour, lanes: by } = view.value;

    router.put(
        BoardController.shareView.url(props.project.id),
        {
            view: shared ? { fields, compact, wide, colour, lanes: by } : null,
        },
        { preserveScroll: true, preserveState: true },
    );
}

const typeIds = computed(() => props.options.types.map((x) => x.id));
const sought = ref({ ...NO_QUICK });
const shows = (field: string) =>
    (view.value.fields as string[]).includes(field);
const rows = computed(() =>
    lanes(
        quick(props.board.cards, sought.value),
        view.value.lanes,
        view.value.lanes === 'priority'
            ? props.options.priorities.map((p) => ({
                  id: p,
                  name: t(`work:priority.${p}`),
              }))
            : props.board.parents,
    ),
);
const creating = ref(false);
const draft = ref('');

/** The quick line could not do it alone: the dialog asks for the rest. */
function more(title: string): void {
    draft.value = title;
    creating.value = true;
}

watch(creating, (now) => {
    if (!now) {
        draft.value = '';
    }
});

const help = ref(false);

/** The next card or the one before, past those a folded row hides. */
function walk(step: number): void {
    const list = [
        ...document.querySelectorAll<HTMLElement>('[data-task-link]'),
    ].filter((l) => l.offsetParent !== null);
    const at = list.indexOf(document.activeElement as HTMLElement);
    const next = at < 0 ? (step > 0 ? 0 : list.length - 1) : at + step;
    list[Math.min(Math.max(next, 0), list.length - 1)]?.focus();
}

useShortcuts({
    '/': () =>
        document.querySelector<HTMLElement>('[name="board-search"]')?.focus(),
    c: () => (creating.value = props.board.may.create),
    j: () => walk(1),
    k: () => walk(-1),
    '?': () => (help.value = true),
});

/** A row is folded per way of making rows: "high" as a priority is not "high" as a label. */
const row = (lane: string) => `lane:${view.value.lanes}:${lane}`;
const dragged = ref<Row | null>(null);
const over = ref<string | null>(null);

function to(card: Row, column: Column): void {
    const status = statusIn(card, column);

    if (column.statuses.includes(card.column)) {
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

/** The row a cell is in: a cell is named by its row and, after the last dash, its column. */
const rowOf = (cell: string) => cell.slice(0, cell.lastIndexOf('-'));

/** Dropping into another row sets the assignee, priority or parent of the card (BL-098). */
function changeOf(card: Row, row: string) {
    const change = laneChange(card, view.value.lanes, row);

    return !change ||
        ('assignee_id' in change
            ? props.board.may.assign
            : props.board.may.rank)
        ? change
        : false;
}

/** Dropped on a card: before it in the order; in another column also to its status. */
function drop(column: Column, before: Row | null, row: string): void {
    const card = dragged.value;
    dragged.value = null;
    over.value = null;

    if (!card || card.id === before?.id) {
        return;
    }

    const change = changeOf(card, row);

    if (change === false) {
        return;
    }

    if (change) {
        router.patch(
            IssueController.update.url(card.id),
            { ...change, version: card.version },
            {
                preserveScroll: true,
                preserveState: true,
                onError: (errors) =>
                    toast.error(
                        Object.values(errors)[0] ?? t('work:errors.no_way'),
                    ),
                onSuccess: () => place(card, column, before),
            },
        );

        return;
    }

    place(card, column, before);
}

function place(card: Row, column: Column, before: Row | null): void {
    if (!column.statuses.includes(card.column)) {
        if (props.board.may.move) {
            to(card, column);
        }
    } else if (before && props.board.may.rank) {
        router.post(
            IssueController.rank.url(card.id),
            { before: before.id },
            { preserveScroll: true, preserveState: true },
        );
    }
}

/** A cell takes the card in its own row, and in another row that sets one of its fields. */
function accepts(cell: string | null): boolean {
    const card = dragged.value;

    if (!card || cell === null) {
        return false;
    }

    if (ownRow(rows.value, card.id, cell)) {
        return true;
    }

    // Into another row and another column takes two steps: both must be allowed.
    const column = props.board.columns[Number(cell.split('-').pop())];
    const sideways = !!column && !column.statuses.includes(card.column);

    return !!changeOf(card, rowOf(cell)) && (!sideways || props.board.may.move);
}

/** A cell lights up when it takes the card. */
function mark(event: Event | null, cell: string | null): void {
    const may = accepts(cell);
    over.value = may ? cell : null;

    if (may) {
        event?.preventDefault();
    }
}

// The same with a finger: press and hold a card, then drag it.
const cardOf = (id: string | null) =>
    props.board.cards.find((c) => c.id === id) ?? null;
const touch = useTouchDrag({
    start: (id) => (dragged.value = cardOf(id)),
    over: (cell) => mark(null, cell),
    drop: (cell, card) => {
        const column =
            props.board.columns[Number(cell?.split('-').pop() ?? NaN)];

        if (column && cell && accepts(cell)) {
            drop(column, cardOf(card), rowOf(cell));
        } else {
            dragged.value = null;
        }
    },
});

const setting = ref(false);
const form = useForm<{
    kind: string;
    columns: {
        name: string;
        statuses: string[];
        limit: string | number | null;
    }[];
    done_days: string | number;
}>({
    kind: props.board.kind,
    columns: [],
    done_days: props.board.done_days,
});
const errors = computed(
    () => form.errors as Record<string, string | undefined>,
);

function arrange(): void {
    form.clearErrors();
    form.kind = props.board.kind;
    form.done_days = props.board.done_days;
    form.columns = props.board.columns.map((c) => ({
        name: c.name,
        statuses: [...c.statuses],
        limit: c.limit,
    }));
    setting.value = true;
}

/** A status stands in one column only. */
function put(id: string, at: number): void {
    form.columns.forEach((c, i) => {
        c.statuses = c.statuses.filter((s) => s !== id);

        if (i === at) {
            c.statuses.push(id);
        }
    });
}

function shift(at: number, way: -1 | 1): void {
    const [column] = form.columns.splice(at, 1);

    if (column) {
        form.columns.splice(at + way, 0, column);
    }
}

function save(): void {
    form.put(BoardController.save.url(props.project.id), {
        preserveScroll: true,
        onSuccess: () => (setting.value = false),
    });
}
</script>

<template>
    <Head :title="`${$t('work:tab.board')}: ${project.name}`" />

    <div class="space-y-6 px-4 py-6">
        <div class="flex flex-wrap items-start justify-between gap-4">
            <Heading
                :title="project.name"
                :description="
                    board.sprint
                        ? [
                              board.sprint.name,
                              board.sprint.end_date
                                  ? $t('work:sprint.until', {
                                        date: formatDay(board.sprint.end_date),
                                    })
                                  : '',
                              board.sprint.goal ?? '',
                          ]
                              .filter(Boolean)
                              .join(' · ')
                        : ''
                "
            />
            <div class="flex flex-wrap gap-2 print:hidden">
                <ShortcutHelp
                    v-model:open="help"
                    :keys="['/', 'c', 'j', 'k', '?']"
                />
                <Button
                    v-if="board.may.manage"
                    variant="outline"
                    data-test="arrange"
                    @click="arrange"
                    >{{ $t('work:board.arrange') }}</Button
                >
                <Button v-if="board.may.create" @click="creating = true">{{
                    $t('work:new')
                }}</Button>
            </div>
        </div>
        <ProjectTabs class="print:hidden" :project="project" current="board" />

        <EmptyState
            v-if="board.kind === 'scrum' && !board.sprint"
            :title="$t('work:board.no_sprint')"
            :description="$t('work:board.no_sprint_hint')"
        >
            <Button as-child
                ><Link :href="BoardController.backlog(project.id)">{{
                    $t('work:tab.backlog')
                }}</Link></Button
            >
        </EmptyState>
        <template v-else>
            <BoardToolbar
                v-model:view="view"
                v-model:quick="sought"
                class="print:hidden"
                :cards="board.cards"
                :priorities="options.priorities"
                :shared="board.view !== null"
                :manage="board.may.manage"
                @share="share(true)"
                @unshare="share(false)"
                @team="follow"
            />
            <QuickAdd
                v-if="board.may.create"
                class="print:hidden"
                :project-id="project.id"
                :types="options.types"
                :sprint-id="board.sprint?.id"
                @more="more"
            />
            <section
                v-for="lane in rows"
                :key="lane.id"
                class="space-y-2"
                :aria-label="lane.name ?? undefined"
            >
                <h2
                    v-if="view.lanes !== 'none' && lane.cards.length"
                    class="text-sm font-medium"
                >
                    <button
                        type="button"
                        class="inline-flex min-h-6 items-center gap-1 rounded-sm ring-ring outline-hidden focus-visible:ring-2"
                        :aria-expanded="!folded(row(lane.id))"
                        data-test="fold-row"
                        @click="collapse(row(lane.id))"
                    >
                        <component
                            :is="
                                folded(row(lane.id))
                                    ? ChevronRight
                                    : ChevronDown
                            "
                            class="size-4 rtl:-scale-x-100"
                            aria-hidden="true"
                        />
                        <bdi>{{ lane.name ?? $t('work:none') }}</bdi>
                        <span
                            v-if="folded(row(lane.id))"
                            class="text-muted-foreground tabular-nums"
                            >{{ lane.cards.length }}</span
                        >
                    </button>
                </h2>
                <div
                    v-show="
                        !lane.cards.length ||
                        view.lanes === 'none' ||
                        !folded(row(lane.id))
                    "
                    class="flex gap-3 overflow-x-auto pb-2 print:flex-wrap print:overflow-visible"
                >
                    <section
                        v-for="(column, i) in board.columns"
                        :key="i"
                        class="shrink-0 rounded-lg border bg-muted/40 p-2"
                        :class="[
                            over === `${lane.id}-${i}`
                                ? 'ring-2 ring-ring'
                                : '',
                            folded(column.name)
                                ? 'w-14'
                                : view.wide
                                  ? 'w-80'
                                  : 'w-64 md:w-auto md:max-w-64 md:min-w-52 md:flex-1',
                        ]"
                        :aria-label="column.name"
                        data-test="column"
                        :data-cell="`${lane.id}-${i}`"
                        @dragover="mark($event, `${lane.id}-${i}`)"
                        @dragleave="over = null"
                        @drop.prevent="drop(column, null, lane.id)"
                    >
                        <h3
                            class="flex items-center justify-between gap-2 px-1 pb-2 text-sm font-medium"
                            :class="folded(column.name) ? 'flex-col' : ''"
                        >
                            <bdi
                                class="min-w-0 break-words"
                                :class="
                                    folded(column.name)
                                        ? 'order-2 [writing-mode:vertical-rl]'
                                        : 'me-auto'
                                "
                                >{{ column.name }}</bdi
                            >
                            <span
                                class="font-normal tabular-nums"
                                :class="
                                    column.limit !== null &&
                                    inColumn(board.cards, column).length >
                                        column.limit
                                        ? 'font-medium text-destructive'
                                        : 'text-muted-foreground'
                                "
                                >{{
                                    column.limit === null
                                        ? inColumn(lane.cards, column).length
                                        : $t(
                                              inColumn(board.cards, column)
                                                  .length > column.limit
                                                  ? 'work:board.over_limit'
                                                  : 'work:board.of_limit',
                                              {
                                                  n: inColumn(
                                                      board.cards,
                                                      column,
                                                  ).length,
                                                  limit: column.limit,
                                              },
                                          )
                                }}</span
                            >
                            <button
                                type="button"
                                class="rounded-sm p-0.5 text-muted-foreground ring-ring outline-hidden hover:text-foreground focus-visible:ring-2 print:hidden"
                                :class="
                                    folded(column.name) ? 'order-first' : ''
                                "
                                :aria-expanded="!folded(column.name)"
                                :aria-label="
                                    $t(
                                        folded(column.name)
                                            ? 'work:board.expand'
                                            : 'work:board.collapse',
                                        { name: column.name },
                                    )
                                "
                                data-test="collapse"
                                @click="collapse(column.name)"
                            >
                                <component
                                    :is="
                                        folded(column.name)
                                            ? ChevronsLeftRight
                                            : ChevronsRightLeft
                                    "
                                    class="size-4"
                                    aria-hidden="true"
                                />
                            </button>
                        </h3>
                        <ul v-if="!folded(column.name)" class="space-y-2">
                            <li
                                v-for="c in inColumn(lane.cards, column)"
                                :key="c.id"
                                class="rounded-md border bg-card text-sm"
                                :class="[
                                    view.compact
                                        ? 'space-y-1 p-2'
                                        : 'space-y-2 p-3',
                                    edge(c, view.colour, today, typeIds),
                                    board.may.move || board.may.rank
                                        ? 'pointer-coarse:select-none pointer-coarse:[-webkit-touch-callout:none]'
                                        : '',
                                    dragged?.id === c.id
                                        ? 'opacity-60 ring-2 ring-ring'
                                        : '',
                                ]"
                                :draggable="board.may.move || board.may.rank"
                                data-test="card"
                                :data-card="c.id"
                                @dragstart="
                                    touch.holding()
                                        ? $event.preventDefault()
                                        : (dragged = c)
                                "
                                @dragend="dragged = null"
                                @touchstart.passive="
                                    (board.may.move || board.may.rank) &&
                                    touch.begin($event, c.id)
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
                                @drop.stop.prevent="drop(column, c, lane.id)"
                            >
                                <Link
                                    class="font-medium break-words underline-offset-4 hover:underline"
                                    :href="IssueController.show.url(c.id)"
                                    draggable="false"
                                    data-task-link
                                    ><bdi>{{ c.title }}</bdi></Link
                                >
                                <p
                                    class="flex flex-wrap items-center gap-x-2 gap-y-1 text-muted-foreground"
                                >
                                    <bdi>{{ c.key }}</bdi>
                                    <bdi v-if="shows('type')">{{ c.type }}</bdi>
                                    <span
                                        v-if="
                                            shows('priority') &&
                                            c.priority !== 'normal'
                                        "
                                        >{{
                                            $t(`work:priority.${c.priority}`)
                                        }}</span
                                    >
                                    <Badge
                                        v-if="shows('points') && c.points"
                                        variant="secondary"
                                        >{{ c.points
                                        }}<span class="sr-only"
                                            >&nbsp;{{
                                                $t('work:field.points')
                                            }}</span
                                        ></Badge
                                    >
                                    <span
                                        v-if="
                                            shows('estimate') &&
                                            c.estimate_minutes
                                        "
                                        ><bdi>{{
                                            $t('work:view.hours', {
                                                hours: formatHours(
                                                    c.estimate_minutes,
                                                ),
                                            })
                                        }}</bdi></span
                                    >
                                    <span
                                        v-if="shows('checklist') && c.checks"
                                        data-test="checks"
                                        >{{
                                            $t('work:board.checks', c.checks)
                                        }}</span
                                    >
                                    <span
                                        v-if="shows('due') && c.due_date"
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
                                <p v-if="shows('assignee') && c.assignee">
                                    <bdi>{{ c.assignee.name }}</bdi>
                                </p>
                                <p
                                    v-if="shows('labels') && c.labels?.length"
                                    class="flex flex-wrap gap-1"
                                >
                                    <Badge
                                        v-for="label in c.labels"
                                        :key="label"
                                        variant="outline"
                                        ><bdi>{{ label }}</bdi></Badge
                                    >
                                </p>
                                <p
                                    v-if="
                                        shows('age') &&
                                        idleDays(c, today, timeZone) >= 7
                                    "
                                    class="text-xs text-muted-foreground"
                                    data-test="idle"
                                >
                                    {{
                                        $t('work:board.idle', {
                                            n: idleDays(c, today, timeZone),
                                        })
                                    }}
                                </p>
                                <MoveMenu
                                    v-if="board.may.move"
                                    :text="$t('work:board.move_to')"
                                    :label="
                                        $t('work:board.move', { key: c.key })
                                    "
                                    :options="
                                        board.columns
                                            .map((x, n) => ({
                                                value: String(n),
                                                text: x.name,
                                            }))
                                            .filter(
                                                (_, n) =>
                                                    n !== i &&
                                                    statusIn(
                                                        c,
                                                        board.columns[n],
                                                    ),
                                            )
                                    "
                                    @choose="
                                        to(c, board.columns[Number($event)])
                                    "
                                />
                            </li>
                        </ul>
                    </section>
                </div>
            </section>
        </template>
    </div>

    <TaskDialog
        v-model:open="creating"
        :project-id="project.id"
        :options="options"
        :sprint-id="board.sprint?.id"
        :title="draft"
    />

    <FormDialog
        v-model:open="setting"
        :title="$t('work:board.arrange')"
        :description="$t('work:board.arrange_hint')"
        :save="$t('core:common.save')"
        :processing="form.processing"
        @submit="save"
    >
        <SelectField
            v-model="form.kind"
            class="sm:col-span-2"
            name="kind"
            :label="$t('work:board.kind')"
            :errors="errors"
            :options="
                ['kanban', 'scrum'].map((k) => ({
                    value: k,
                    text: $t(`work:board.${k}`),
                }))
            "
        />
        <TextField
            v-if="form.kind === 'kanban' || errors.done_days"
            v-model="form.done_days"
            class="sm:col-span-2"
            name="done_days"
            type="number"
            :label="$t('work:board.done_days')"
            :errors="errors"
        />
        <InputError class="sm:col-span-2" :message="errors.columns" />
        <fieldset
            v-for="(c, i) in form.columns"
            :key="i"
            class="grid gap-3 rounded-lg border p-3 sm:col-span-2 sm:grid-cols-2"
        >
            <legend class="px-1 text-sm text-muted-foreground">
                {{ $t('work:board.column', { n: i + 1 }) }}
            </legend>
            <TextField
                v-model="c.name"
                :name="`columns.${i}.name`"
                :label="$t('work:board.name')"
                :errors="errors"
                :maxlength="60"
                required
            />
            <TextField
                v-model="c.limit"
                :name="`columns.${i}.limit`"
                type="number"
                :label="$t('work:board.limit')"
                :errors="errors"
            />
            <div class="flex flex-wrap gap-2 sm:col-span-2">
                <Button
                    type="button"
                    size="sm"
                    variant="outline"
                    :disabled="i === 0"
                    @click="shift(i, -1)"
                    >{{ $t('work:earlier') }}</Button
                >
                <Button
                    type="button"
                    size="sm"
                    variant="outline"
                    :disabled="i === form.columns.length - 1"
                    @click="shift(i, 1)"
                    >{{ $t('work:later') }}</Button
                >
                <Button
                    type="button"
                    size="sm"
                    variant="ghost"
                    @click="form.columns.splice(i, 1)"
                    >{{ $t('work:remove') }}</Button
                >
            </div>
        </fieldset>
        <div class="flex flex-wrap gap-2 sm:col-span-2">
            <Button
                type="button"
                variant="outline"
                @click="
                    form.columns.push({ name: '', statuses: [], limit: null })
                "
                >{{ $t('work:board.add_column') }}</Button
            >
            <Button type="button" variant="ghost" @click="form.columns = []">{{
                $t('work:board.per_status')
            }}</Button>
        </div>
        <SelectField
            v-for="s in form.columns.length > 0 ? statuses : []"
            :key="s.id"
            :model-value="
                String(form.columns.findIndex((c) => c.statuses.includes(s.id)))
            "
            :name="`status-${s.id}`"
            :label="
                $t('work:board.status', { name: s.name, workflow: s.workflow })
            "
            :errors="{}"
            :options="[
                { value: '-1', text: $t('work:board.own_column') },
                ...form.columns.map((c, i) => ({
                    value: String(i),
                    text: c.name || $t('work:board.column', { n: i + 1 }),
                })),
            ]"
            @update:model-value="put(s.id, Number($event))"
        />
    </FormDialog>
</template>
