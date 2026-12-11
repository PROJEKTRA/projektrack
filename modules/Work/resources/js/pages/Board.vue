<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { computed, ref, useId } from 'vue';
import { toast } from 'vue-sonner';
import BoardController from '@/actions/Modules/Work/Http/BoardController';
import IssueController from '@/actions/Modules/Work/Http/IssueController';
import EmptyState from '@/components/EmptyState.vue';
import FormDialog from '@/components/FormDialog.vue';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import SelectField from '@/components/SelectField.vue';
import TextField from '@/components/TextField.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { formatDay } from '@/i18n/formats';
import { t } from '@/i18n/strings';
import type { Lanes } from '../board';
import { inColumn, lanes, statusIn } from '../board';
import ProjectTabs from '../components/ProjectTabs.vue';
import TaskDialog from '../components/TaskDialog.vue';
import type { Column, Named, Options, Project, Row, Sprint } from '../types';

const props = defineProps<{
    project: Project;
    board: {
        kind: 'kanban' | 'scrum';
        columns: Column[];
        cards: Row[];
        parents: Named[];
        sprint: Sprint | null;
        may: {
            move: boolean;
            rank: boolean;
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

const uid = useId();
const by = ref<Lanes>('none');
const rows = computed(() =>
    lanes(props.board.cards, by.value, props.board.parents),
);
const creating = ref(false);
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

/** Dropped on a card: before it in the order; in another column also to its status. */
function drop(column: Column, before: Row | null): void {
    const card = dragged.value;
    dragged.value = null;
    over.value = null;

    if (!card || card.id === before?.id) {
        return;
    }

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

function chosen(card: Row, event: Event): void {
    const select = event.target as HTMLSelectElement;
    const column = props.board.columns[Number(select.value)];
    select.value = '';

    if (column) {
        to(card, column);
    }
}

const setting = ref(false);
const form = useForm<{
    kind: string;
    columns: {
        name: string;
        statuses: string[];
        limit: string | number | null;
    }[];
}>({ kind: props.board.kind, columns: [] });
const errors = computed(
    () => form.errors as Record<string, string | undefined>,
);

function arrange(): void {
    form.clearErrors();
    form.kind = props.board.kind;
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
            <div class="flex flex-wrap gap-2">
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
        <ProjectTabs :project="project" current="board" />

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
            <SelectField
                v-model="by"
                class="max-w-xs"
                name="lanes"
                :label="$t('work:board.lanes')"
                :errors="{}"
                :options="
                    ['none', 'assignee', 'parent'].map((v) => ({
                        value: v,
                        text: $t(`work:board.by_${v}`),
                    }))
                "
            />
            <section
                v-for="lane in rows"
                :key="lane.id"
                class="space-y-2"
                :aria-label="lane.name ?? undefined"
            >
                <h2 v-if="by !== 'none'" class="text-sm font-medium">
                    <bdi>{{ lane.name ?? $t('work:none') }}</bdi>
                </h2>
                <div class="flex gap-3 overflow-x-auto pb-2">
                    <section
                        v-for="(column, i) in board.columns"
                        :key="i"
                        class="w-64 shrink-0 rounded-lg border bg-muted/40 p-2"
                        :class="
                            over === `${lane.id}-${i}` ? 'ring-2 ring-ring' : ''
                        "
                        :aria-label="column.name"
                        data-test="column"
                        @dragover.prevent="over = `${lane.id}-${i}`"
                        @dragleave="over = null"
                        @drop.prevent="drop(column, null)"
                    >
                        <h3
                            class="flex items-center justify-between gap-2 px-1 pb-2 text-sm font-medium"
                        >
                            <bdi>{{ column.name }}</bdi>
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
                        </h3>
                        <ul class="space-y-2">
                            <li
                                v-for="c in inColumn(lane.cards, column)"
                                :key="c.id"
                                class="space-y-2 rounded-md border bg-card p-3 text-sm"
                                :draggable="board.may.move || board.may.rank"
                                data-test="card"
                                @dragstart="dragged = c"
                                @dragend="dragged = null"
                                @drop.stop.prevent="drop(column, c)"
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
                                    <bdi>{{ c.type }}</bdi>
                                    <span v-if="c.priority !== 'normal'">{{
                                        $t(`work:priority.${c.priority}`)
                                    }}</span>
                                    <Badge v-if="c.points" variant="secondary"
                                        >{{ c.points
                                        }}<span class="sr-only"
                                            >&nbsp;{{
                                                $t('work:field.points')
                                            }}</span
                                        ></Badge
                                    >
                                    <bdi v-if="c.due_date">{{
                                        formatDay(c.due_date)
                                    }}</bdi>
                                </p>
                                <p v-if="c.assignee">
                                    <bdi>{{ c.assignee.name }}</bdi>
                                </p>
                                <template v-if="board.may.move">
                                    <label
                                        class="sr-only"
                                        :for="`${uid}-${c.id}`"
                                        >{{
                                            $t('work:board.move', {
                                                key: c.key,
                                            })
                                        }}</label
                                    >
                                    <select
                                        :id="`${uid}-${c.id}`"
                                        class="h-7 w-full rounded-input border border-input bg-transparent px-2 text-xs"
                                        data-test="move"
                                        @change="chosen(c, $event)"
                                    >
                                        <option value="">
                                            {{ $t('work:board.move_to') }}
                                        </option>
                                        <template
                                            v-for="(x, n) in board.columns"
                                            :key="n"
                                        >
                                            <option
                                                v-if="n !== i && statusIn(c, x)"
                                                :value="n"
                                            >
                                                {{ x.name }}
                                            </option>
                                        </template>
                                    </select>
                                </template>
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
