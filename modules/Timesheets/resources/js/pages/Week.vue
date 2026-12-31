<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { ChevronDown, ChevronLeft, ChevronRight, Clock } from '@lucide/vue';
import TimesheetTabs from '../components/TimesheetTabs.vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import {
    computed,
    nextTick,
    onBeforeUnmount,
    reactive,
    ref,
    useTemplateRef,
    watch,
} from 'vue';
import TimesheetController from '@/actions/Modules/Timesheets/Http/TimesheetController';
import EmptyState from '@/components/EmptyState.vue';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import SelectField from '@/components/SelectField.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { formatDay } from '@/i18n/formats';
import { t } from '@/i18n/strings';
import { dayNumber, weekday } from '@/lib/gantt';
import { formatHours, parseHours } from '@/lib/hours';
import { requestJson } from '@/lib/requestJson';
import { noteKeys } from '@/lib/shortcuts';
import AddTask from '../components/AddTask.vue';
import RecurringLink from '../components/RecurringLink.vue';
import TimerBar from '../components/TimerBar.vue';
import { booked, keyOf, rowKey, rowText } from '../rows';
import type { Package, Task } from '../rows';

type Entry = {
    id: string;
    work_package_id: string;
    job_role_id?: string | null;
    date: string;
    duration_minutes: number;
    billable_minutes: number;
    description: string | null;
    status: string;
    reject_reason: string | null;
    correction: boolean;
    /** Who approved it, and whose deputy that was (S-1844). */
    approved?: { by: string; for: string | null } | null;
};
type Cell = {
    text: string;
    saved: number;
    note: string;
    fixed: number;
    reason: string | null;
    error: string | null;
    busy: boolean;
    /** Several notes stand on the task that day: they are changed there. */
    many?: boolean;
};

const props = defineProps<{
    from: string;
    days: {
        date: string;
        locked: boolean;
        /** Own absence or public holiday; "away" days take no new time. */
        off?: { label: string; away: boolean } | null;
    }[];
    packages: Package[];
    bookable: string[];
    entries: Entry[];
    dayWarning: number;
    canBook: boolean;
    /** What of the entries is on tasks (S-1842); null without tasks. */
    tasks?:
        | {
              issue_id: string;
              entry_id: string;
              key: string | null;
              title: string | null;
              minutes: number;
              note: string | null;
          }[]
        | null;
    /** Days a recurring booking proposes. */
    proposals?: number;
    /** Where a company of one person lets its own time count as approved. */
    ownApproval?: string | null;
    timer: { work_package_id: string; started_at: string; name: string } | null;
}>();

defineOptions({
    layout: () => ({
        breadcrumbs: [
            { title: t('timesheets:title'), href: TimesheetController.index() },
        ],
    }),
});

const rows = ref<string[]>([]);
const cells = reactive<Record<string, Cell>>({});
const adding = ref('');
const selected = ref<string | null>(null);
type Before = { key: string; minutes: number; note: string };
// Emptying a work package empties its tasks: all of it comes back.
const undo = ref<Before[] | null>(null);
// The tasks below a row, and the rows that show them (S-1842).
const under = reactive<Record<string, Task[]>>({});
const opened = reactive(new Set<string>());
// A quiet "saved" cue after a cell is stored; it fades out by itself.
const saved = ref(false);
let savedTimer: number | undefined;
onBeforeUnmount(() => window.clearTimeout(savedTimer));

// The time of a row that is on none of its tasks.
const REST = '-';
const key = (row: string, date: string, task?: string) =>
    task ? `${row}|${date}|${task}` : `${row}|${date}`;
const blank = (): Cell => ({
    text: '',
    saved: 0,
    note: '',
    fixed: 0,
    reason: null,
    error: null,
    busy: false,
});

/** The line "without a task" is what the tasks leave of the work package. */
function rest(row: string, date: string): void {
    const whole = cells[key(row, date)];
    const tasks = (under[row] ?? []).map((i) => cells[key(row, date, i.id)]);
    const left = (of: 'saved' | 'fixed') =>
        whole[of] - tasks.reduce((sum, c) => sum + (c?.[of] ?? 0), 0);
    // Less than its tasks: only in weeks from before the tasks were shown.
    const saved = Math.max(0, left('saved'));
    const at = key(row, date, REST);
    const old = cells[at];
    cells[key(row, date, REST)] = {
        ...blank(),
        // What was typed and waits to be stored stays.
        text:
            old && parse(old.text) !== old.saved
                ? old.text
                : saved
                  ? formatHours(saved)
                  : '',
        saved,
        // A note that is being written, and why the time before was refused, stay as well.
        note: old && selected.value === at ? old.note : whole.note,
        fixed: left('fixed'),
        reason: whole.reason,
        error: old?.error ?? null,
    };
}

function putUnder(row: string, task: Task): void {
    under[row] ??= [];

    if (under[row].some((i) => i.id === task.id)) {
        return;
    }

    under[row].push(task);

    for (const day of props.days) {
        cells[key(row, day.date, task.id)] ??= blank();
    }
}

/** What of the entries is on tasks, below the row of each entry. */
function loadTasks(): void {
    const added = Object.entries(under);

    for (const [row] of added) {
        delete under[row];
    }

    for (const time of props.tasks ?? []) {
        const entry = props.entries.find((e) => e.id === time.entry_id);

        if (!entry) {
            continue;
        }

        const row = rowKey(entry.work_package_id, entry.job_role_id);
        putUnder(row, { id: time.issue_id, key: time.key, title: time.title });
        const cell = cells[key(row, entry.date, time.issue_id)];

        // The row changes one entry: what stands in another one that day stays beside it.
        if (entry !== editOf(row, entry.date)) {
            cell.fixed += time.minutes;
            continue;
        }

        cell.many = cell.saved > 0;
        cell.saved += time.minutes;
        cell.text = formatHours(cell.saved);
        cell.note = [cell.note, time.note]
            .filter(Boolean)
            .join('; ')
            .slice(0, 500);
    }

    // A task that was added stays, also before it has time.
    for (const [row, tasks] of added) {
        if (cells[key(row, props.days[0].date)]) {
            tasks.filter((i) => i.key).forEach((i) => putUnder(row, i));
        }
    }

    for (const row of Object.keys(under)) {
        props.days.forEach((day) => rest(row, day.date));
    }
}

const isOpen = (e: Entry) =>
    ['draft', 'rejected'].includes(e.status) && !e.correction;
const ofCell = (row: string, date: string) =>
    props.entries.filter(
        (e) =>
            rowKey(e.work_package_id, e.job_role_id) === row && e.date === date,
    );
const editOf = (row: string, date: string) => ofCell(row, date).find(isOpen);

function load(): void {
    rows.value = [
        ...new Set(
            props.entries.map((e) => rowKey(e.work_package_id, e.job_role_id)),
        ),
    ];

    // Few packages: all of them at once, so nothing has to be added first.
    if (props.packages.length <= 8) {
        rows.value = props.packages.map(keyOf);
    }

    for (const k of Object.keys(cells)) {
        delete cells[k];
    }

    for (const p of props.packages) {
        for (const day of props.days) {
            const own = ofCell(keyOf(p), day.date);
            const edit = editOf(keyOf(p), day.date);
            cells[key(keyOf(p), day.date)] = {
                text: edit ? formatHours(edit.duration_minutes) : '',
                saved: edit?.duration_minutes ?? 0,
                note: edit?.description ?? '',
                fixed: own
                    .filter((e) => e !== edit)
                    .reduce((sum, e) => sum + e.duration_minutes, 0),
                reason: edit?.reject_reason ?? null,
                error: null,
                busy: false,
            };
        }
    }

    loadTasks();
    undo.value = null;
    selected.value = null;
}

watch(() => props.entries, load, { immediate: true });

const shown = computed(() =>
    props.packages.filter((p) => rows.value.includes(keyOf(p))),
);
type Line = {
    id: string;
    row: string;
    p: Package;
    /** Below the work package: a task, or the time without one. */
    task?: Task;
    rest?: boolean;
    /** Its tasks are shown: the sum of them stands here and nothing is typed. */
    open: boolean;
    /** Its place for the arrow keys. */
    at: number;
};
const lines = computed<Line[]>(() => {
    let at = 0;

    return shown.value.flatMap((p) => {
        const row = keyOf(p);
        const open = opened.has(row) && (under[row]?.length ?? 0) > 0;
        const own = { row, p, open: false };

        return [
            { ...own, id: row, open, at: open ? -1 : at++ },
            ...(open
                ? [
                      ...under[row].map((task) => ({
                          ...own,
                          id: `${row}|${task.id}`,
                          task,
                          at: at++,
                      })),
                      { ...own, id: `${row}|${REST}`, rest: true, at: at++ },
                  ]
                : []),
        ];
    });
});
const cellKey = (line: Line, date: string) =>
    key(line.row, date, line.rest ? REST : line.task?.id);
const cellOf = (line: Line, date: string) => cells[cellKey(line, date)];
const nameOf = (line: Line): string => {
    const task = line.task?.key
        ? `${line.task.key} ${line.task.title}`
        : t('timesheets:tasks.hidden');
    const name = line.task ? task : line.p.name;

    // A task can stand below two job roles.
    return [name, line.p.role, line.rest ? t('timesheets:tasks.without') : null]
        .filter(Boolean)
        .join(' · ');
};
const testOf = (line: Line, date: string) =>
    `cell-${line.task ? line.task.key : line.p.code}${line.rest ? '-rest' : ''}-${date}`;

const addable = computed(() =>
    props.packages.filter((p) => !rows.value.includes(keyOf(p))),
);
const minutesOf = (c: Cell | undefined) => (c ? c.saved + c.fixed : 0);
const dayTotal = (date: string) =>
    props.packages.reduce(
        (sum, p) => sum + minutesOf(cells[key(keyOf(p), date)]),
        0,
    );
const rowTotal = (line: Line) =>
    props.days.reduce((sum, d) => sum + minutesOf(cellOf(line, d.date)), 0);
const weekTotal = computed(() =>
    props.days.reduce((sum, d) => sum + dayTotal(d.date), 0),
);
const handIn = useForm({});
const refused = computed(
    () => handIn.errors as Record<string, string | undefined>,
);
// Handed in and not decided yet: the page says that somebody else has to act now.
const waits = computed(() =>
    props.entries
        .filter((e) => e.status === 'submitted')
        .reduce((sum, e) => sum + e.duration_minutes, 0),
);
/** What was not stored, for a cell that is not chosen any more: a red border alone explains nothing. */
const wrong = computed(() =>
    lines.value.flatMap((line) =>
        props.days
            .filter(
                (d) =>
                    cellOf(line, d.date)?.error &&
                    cellKey(line, d.date) !== selected.value,
            )
            .map((d) => ({
                name: nameOf(line),
                why: `, ${formatDay(d.date)}: ${cellOf(line, d.date).error}`,
            })),
    ),
);
const anyDraft = computed(() => Object.values(cells).some((c) => c.saved > 0));

function parse(text: string): number | null {
    return text.trim() === '' ? 0 : parseHours(text);
}

// One after the other: what a work package has is known once the time before is stored.
let before: Promise<void> = Promise.resolve();
let waiting = 0;
// The server has other time than this page: changed in another window.
let stale = false;

function save(k: string, keepUndo = true): Promise<void> {
    waiting++;

    return (before = before
        .then(() => store(k, keepUndo))
        // One that fails does not hold up the next.
        .catch(() => {
            if (cells[k]) {
                cells[k].busy = false;
                cells[k].error = t('timesheets:save_failed');
            }
        })
        .then(() => {
            if (--waiting === 0 && stale) {
                stale = false;
                router.reload({ only: ['entries', 'tasks'] });
            }
        }));
}

/** The week is handed in with all of it: what was just typed is stored first. */
async function submit(): Promise<void> {
    await before;

    // The message of a refused entry stands below the table, for the cell that is chosen.
    const wrong = Object.keys(cells).find((k) => cells[k].error);

    if (wrong) {
        selected.value = wrong;

        return;
    }

    handIn
        .transform(() => ({ date: props.from }))
        .post(TimesheetController.submit.url());
}

async function store(k: string, keepUndo: boolean): Promise<void> {
    const cell = cells[k];

    // Another week was opened meanwhile.
    if (!cell) {
        return;
    }

    const minutes = parse(cell.text);

    // The longest local day; the server refuses more than the day has with its own message.
    if (minutes === null || minutes > 1560) {
        cell.error = t('timesheets:invalid');

        return;
    }

    const [row, date, task] = k.split('|');
    const whole = cells[key(row, date)];
    const tasks = (under[row] ?? []).map((i) => key(row, date, i.id));
    const changed = [k, ...(task || minutes > 0 ? [] : tasks)];
    // Several notes, or a task that is gone, can not be brought back as they were.
    const lost = changed.some((i) => {
        const id = i.split('|')[2];

        return (
            cells[i].many ||
            (id &&
                id !== REST &&
                under[row].some((o) => o.id === id && o.key === null))
        );
    });
    const was: Before[] = changed
        .map((i) => ({ key: i, minutes: cells[i].saved, note: cells[i].note }))
        .filter((b, i) => i === 0 || b.minutes > 0)
        .reverse();
    cell.busy = true;
    const result = await requestJson<{ entry: Entry | null }>(
        'PUT',
        TimesheetController.book.url(),
        {
            ...booked(row),
            date,
            minutes,
            ...(task === REST ? { without_task: true } : {}),
            ...(task && task !== REST ? { issue_id: task } : {}),
            ...(cell.many ? {} : { description: cell.note || null }),
        },
    );
    cell.busy = false;

    if (!result.ok) {
        cell.error = result.message ?? t('timesheets:save_failed');
        selected.value = k;

        return;
    }

    cell.error = null;
    cell.reason = null;

    if (keepUndo && cell.saved !== minutes) {
        undo.value = lost ? null : was;
    }

    const expected = whole.saved + minutes - cell.saved;
    const entry = result.data.entry;
    cell.saved = minutes;
    cell.text = minutes === 0 ? '' : formatHours(minutes);

    if (task) {
        whole.saved = entry?.duration_minutes ?? 0;
        whole.text = whole.saved === 0 ? '' : formatHours(whole.saved);
        whole.note = entry?.description ?? '';
        whole.reason = entry?.reject_reason ?? null;
        stale ||= whole.saved !== expected;
    } else if (minutes === 0) {
        for (const i of tasks) {
            Object.assign(cells[i], { saved: 0, text: '', many: false });
        }
    }

    if (minutes === 0) {
        cell.many = false;
    }

    if (tasks.length > 0) {
        rest(row, date);
    }

    saved.value = true;
    window.clearTimeout(savedTimer);
    savedTimer = window.setTimeout(() => (saved.value = false), 4000);
}

/**
 * What was wrong is taken out again: the cell shows what is stored. While typing and not on leaving the cell, or
 * the message would go under the finger that presses the button below it, and the press would miss.
 */
function onType(k: string, text: string): void {
    if (parse(text) === cells[k].saved) {
        cells[k].error = null;
    }
}

function onChange(k: string): void {
    if (parse(cells[k].text) !== cells[k].saved) {
        void save(k);
    }
}

async function undoLast(): Promise<void> {
    const last = undo.value;

    if (last) {
        undo.value = null;

        for (const cell of last) {
            cells[cell.key].text = cell.minutes
                ? formatHours(cell.minutes)
                : '';
            cells[cell.key].note = cell.note;
            await save(cell.key, false);
        }
    }
}

noteKeys([
    {
        keys: ['↑', '↓', '←', '→'],
        text: 'timesheets:keys.week',
        on: () => rows.value.length > 0,
    },
]);

/** Arrow keys and Enter move between cells. */
function onKey(event: KeyboardEvent, row: number, column: number): void {
    const input = event.target as HTMLInputElement;
    const atEdge = input.selectionStart === input.selectionEnd;
    const rtl = document.documentElement.dir === 'rtl' ? -1 : 1;
    let [r, c] = [row, column];

    if (event.key === 'ArrowUp') {
        r--;
    } else if (event.key === 'ArrowDown' || event.key === 'Enter') {
        r++;
    } else if (
        event.key === 'ArrowLeft' &&
        atEdge &&
        input.selectionStart === 0
    ) {
        c -= rtl;
    } else if (
        event.key === 'ArrowRight' &&
        atEdge &&
        input.selectionStart === input.value.length
    ) {
        c += rtl;
    } else {
        return;
    }

    event.preventDefault();
    document
        .querySelector<HTMLInputElement>(`[data-cell="${r}-${c}"]`)
        ?.focus();
}

function addRow(id: string): void {
    if (id) {
        rows.value.push(id);
        adding.value = '';
    }
}

/** A task is added below its work package, in each job the person has there. */
function addTask(task: Task & { work_package_id: string }): void {
    for (const p of props.packages) {
        if (p.id === task.work_package_id && !p.gone) {
            const row = keyOf(p);

            if (!rows.value.includes(row)) {
                rows.value.push(row);
            }

            putUnder(row, { id: task.id, key: task.key, title: task.title });
            props.days.forEach((day) => rest(row, day.date));
            opened.add(row);
        }
    }
}

function week(offset: number): string {
    const day = new Date(`${props.from}T00:00:00Z`);
    day.setUTCDate(day.getUTCDate() + offset * 7);

    return day.toISOString().slice(0, 10);
}

const current = computed(() => (selected.value ? cells[selected.value] : null));
const onTask = computed(() => {
    const task = selected.value?.split('|')[2];

    return task !== undefined && task !== REST;
});

// The note opens below the table: bring it into view, the keyboard may cover it.
const noteBox = useTemplateRef<HTMLElement>('noteBox');
watch(selected, async (k, was) => {
    // Only when the note opens, not at every step of the arrow keys.
    if (k && !was) {
        await nextTick();
        noteBox.value?.scrollIntoView?.({ block: 'nearest' });
    }
});

/** Who approved what of the week, with the days. */
const approvals = computed(() => {
    const found = new Map<
        string,
        { by: string; for: string | null; days: Set<string> }
    >();
    for (const e of props.entries) {
        if (e.approved) {
            const key = JSON.stringify([e.approved.by, e.approved.for]);
            const one = found.get(key) ?? { ...e.approved, days: new Set() };
            one.days.add(e.date);
            found.set(key, one);
        }
    }

    return [...found.values()].map((a) =>
        t(a.for ? 'timesheets:approved_by_for' : 'timesheets:approved_by', {
            by: a.by,
            for: a.for ?? '',
            days: [...a.days]
                .sort()
                .map((d) => formatDay(d))
                .join(', '),
        }),
    );
});
</script>

<template>
    <Head :title="$t('timesheets:title')" />

    <div class="space-y-6 px-4 py-6">
        <div class="flex flex-wrap items-start justify-between gap-4">
            <Heading
                :title="$t('timesheets:title')"
                about="time"
                :description="$t('timesheets:description')"
            />
        </div>
        <TimesheetTabs current="week" />
        <div class="flex flex-wrap gap-2">
            <Button as-child size="icon" variant="outline"
                ><Link
                    :href="
                        TimesheetController.index({
                            query: { date: week(-1) },
                        })
                    "
                    :aria-label="$t('timesheets:previous')"
                    data-test="week-before"
                    ><ChevronLeft aria-hidden="true" /></Link
            ></Button>
            <bdi
                class="self-center text-center font-medium tabular-nums"
                data-test="week-range"
                >{{
                    $t('timesheets:week.range', {
                        from: formatDay(days[0].date),
                        to: formatDay(days[days.length - 1].date),
                    })
                }}</bdi
            >
            <Button as-child size="icon" variant="outline"
                ><Link
                    :href="
                        TimesheetController.index({
                            query: { date: week(1) },
                        })
                    "
                    :aria-label="$t('timesheets:next')"
                    data-test="week-after"
                    ><ChevronRight aria-hidden="true" /></Link
            ></Button>
            <Button as-child variant="secondary"
                ><Link :href="TimesheetController.index()">{{
                    $t('timesheets:today')
                }}</Link></Button
            >
        </div>

        <ul
            v-if="approvals.length > 0"
            class="space-y-1 text-sm text-muted-foreground"
            data-test="approved-by"
        >
            <li v-for="line in approvals" :key="line">{{ line }}</li>
        </ul>

        <p
            v-if="waits > 0"
            class="flex items-center gap-2 rounded-lg border bg-muted/50 px-3 py-2 text-sm"
            role="status"
            data-test="week-waits"
        >
            <Clock class="size-4 shrink-0" aria-hidden="true" />
            {{ $t('timesheets:week.waits', { hours: formatHours(waits) }) }}
        </p>

        <RecurringLink v-if="canBook" :proposals="proposals ?? 0" />

        <TimerBar
            v-if="canBook && (timer || bookable.length > 0)"
            :timer="timer"
            :options="
                packages
                    .filter((p) => bookable.includes(p.id) && !p.gone)
                    .map((p) => ({ value: keyOf(p), text: rowText(p) }))
            "
        />

        <EmptyState
            v-if="packages.length === 0"
            :icon="Clock"
            :title="$t('timesheets:empty')"
            :description="$t('core:what.time.is')"
        />
        <div v-else class="relative overflow-x-auto rounded-lg border">
            <table class="w-full text-sm">
                <thead class="bg-muted/50 text-muted-foreground">
                    <tr>
                        <th
                            scope="col"
                            class="px-3 py-2 text-start font-medium"
                        >
                            {{ $t('timesheets:work_package') }}
                        </th>
                        <th
                            v-for="day in days"
                            :key="day.date"
                            scope="col"
                            class="px-1 py-2 text-center font-medium"
                        >
                            <Link
                                class="hover:underline"
                                :href="
                                    TimesheetController.day({
                                        query: { date: day.date },
                                    })
                                "
                                ><span
                                    class="block"
                                    :data-test="`weekday-${day.date}`"
                                    >{{
                                        $t(
                                            `timesheets:calendar.weekday.${weekday(dayNumber(day.date)) + 1}`,
                                        )
                                    }}</span
                                ><bdi>{{ formatDay(day.date) }}</bdi></Link
                            >
                            <span
                                v-if="day.off"
                                class="block text-xs font-normal"
                                :title="$t('timesheets:day_off')"
                                :data-test="`off-${day.date}`"
                                ><bdi>{{ day.off.label }}</bdi></span
                            >
                        </th>
                        <th scope="col" class="px-3 py-2 text-end font-medium">
                            {{ $t('timesheets:total') }}
                        </th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="line in lines" :key="line.id" class="border-t">
                        <th
                            v-if="line.task || line.rest"
                            scope="row"
                            class="py-2 ps-10 pe-3 text-start font-normal"
                            :data-test="`line-${line.task?.key ?? 'rest'}`"
                        >
                            <template v-if="line.task?.key"
                                ><bdi class="font-medium">{{
                                    line.task.key
                                }}</bdi
                                >{{ ' ' }}
                                <bdi>{{ line.task.title }}</bdi></template
                            >
                            <span v-else class="text-muted-foreground">{{
                                line.task
                                    ? $t('timesheets:tasks.hidden')
                                    : $t('timesheets:tasks.without')
                            }}</span>
                        </th>
                        <th
                            v-else
                            scope="row"
                            class="px-3 py-2 text-start font-normal"
                        >
                            <span class="flex items-start gap-1">
                                <button
                                    v-if="under[line.row]?.length"
                                    type="button"
                                    class="-ms-2 inline-flex size-9 shrink-0 items-center justify-center rounded-md hover:bg-muted"
                                    :aria-expanded="line.open"
                                    :aria-label="
                                        $t('timesheets:tasks.show', {
                                            package: nameOf(line),
                                        })
                                    "
                                    :data-test="`tasks-of-${line.p.code}`"
                                    @click="
                                        line.open
                                            ? opened.delete(line.row)
                                            : opened.add(line.row)
                                    "
                                >
                                    <ChevronDown
                                        v-if="line.open"
                                        class="size-4"
                                        aria-hidden="true"
                                    />
                                    <ChevronRight
                                        v-else
                                        class="size-4"
                                        aria-hidden="true"
                                    />
                                </button>
                                <span>
                                    <span class="block font-medium"
                                        ><bdi>{{ line.p.code }}</bdi
                                        >{{ ' ' }}
                                        <bdi>{{ line.p.name }}</bdi></span
                                    >
                                    <bdi
                                        class="text-xs text-muted-foreground"
                                        >{{ line.p.project }}</bdi
                                    >
                                    <bdi
                                        v-if="line.p.role"
                                        class="block text-xs font-medium"
                                        data-test="row-role"
                                        >{{ line.p.role }}</bdi
                                    >
                                </span>
                            </span>
                        </th>
                        <td
                            v-for="(day, c) in days"
                            :key="day.date"
                            class="min-w-20 px-1 py-2 text-center"
                        >
                            <span
                                v-if="line.open"
                                class="font-medium tabular-nums"
                                :data-test="testOf(line, day.date)"
                                >{{
                                    formatHours(
                                        minutesOf(cellOf(line, day.date)),
                                    )
                                }}</span
                            >
                            <template v-else>
                                <Input
                                    v-model="cellOf(line, day.date).text"
                                    inputmode="decimal"
                                    class="h-9 text-center tabular-nums"
                                    :class="
                                        cellOf(line, day.date).reason
                                            ? 'border-destructive'
                                            : ''
                                    "
                                    :data-cell="`${line.at}-${c}`"
                                    :data-test="testOf(line, day.date)"
                                    :aria-label="
                                        $t('timesheets:cell_label', {
                                            package: nameOf(line),
                                            date: formatDay(day.date),
                                        })
                                    "
                                    :aria-invalid="
                                        cellOf(line, day.date).error
                                            ? true
                                            : undefined
                                    "
                                    :disabled="
                                        !canBook ||
                                        day.locked ||
                                        ((day.off?.away || line.p.gone) &&
                                            !cellOf(line, day.date).saved) ||
                                        !bookable.includes(line.p.id) ||
                                        (line.task?.key === null &&
                                            !cellOf(line, day.date).saved)
                                    "
                                    @focus="selected = cellKey(line, day.date)"
                                    @update:model-value="
                                        onType(
                                            cellKey(line, day.date),
                                            String($event),
                                        )
                                    "
                                    @change="onChange(cellKey(line, day.date))"
                                    @keydown="onKey($event, line.at, c)"
                                />
                                <span
                                    v-if="cellOf(line, day.date).fixed"
                                    class="text-xs text-muted-foreground tabular-nums"
                                    :title="
                                        $t('timesheets:locked_value', {
                                            hours: formatHours(
                                                cellOf(line, day.date).fixed,
                                            ),
                                        })
                                    "
                                    >{{
                                        formatHours(
                                            cellOf(line, day.date).fixed,
                                        )
                                    }}</span
                                >
                            </template>
                        </td>
                        <td class="px-3 py-2 text-end tabular-nums">
                            {{ formatHours(rowTotal(line)) }}
                        </td>
                    </tr>
                </tbody>
                <tfoot class="border-t font-medium">
                    <tr>
                        <th scope="row" class="px-3 py-2 text-start">
                            {{ $t('timesheets:total') }}
                        </th>
                        <td
                            v-for="day in days"
                            :key="day.date"
                            class="px-1 py-2 text-center tabular-nums"
                            :class="
                                dayTotal(day.date) > dayWarning
                                    ? 'text-destructive'
                                    : ''
                            "
                            :title="
                                dayTotal(day.date) > dayWarning
                                    ? $t('timesheets:long_day', {
                                          hours: formatHours(dayWarning),
                                      })
                                    : undefined
                            "
                            :data-test="`total-${day.date}`"
                        >
                            {{ formatHours(dayTotal(day.date)) }}
                        </td>
                        <td
                            class="px-3 py-2 text-end tabular-nums"
                            data-test="week-total"
                        >
                            {{ formatHours(weekTotal) }}
                        </td>
                    </tr>
                </tfoot>
            </table>
        </div>

        <div
            v-if="current && selected"
            ref="noteBox"
            class="max-w-xl space-y-2"
            role="status"
        >
            <p v-if="current.error" class="text-sm text-destructive">
                {{ current.error }}
            </p>
            <p v-if="current.reason" class="text-sm text-destructive">
                <bdi>{{
                    $t('timesheets:rejected_note', { reason: current.reason })
                }}</bdi>
            </p>
            <Input
                v-if="!current.many"
                v-model="current.note"
                dir="auto"
                :maxlength="onTask ? 500 : 10000"
                :placeholder="$t('timesheets:note')"
                :aria-label="$t('timesheets:note')"
                data-test="note"
                @change="current.text && save(selected)"
            />
        </div>

        <div class="flex flex-wrap items-end gap-4">
            <SelectField
                v-if="addable.length > 0 && canBook"
                v-model="adding"
                name="add"
                :label="$t('timesheets:add_row')"
                :errors="{}"
                :options="[
                    { value: '', text: '' },
                    ...addable.map((p) => ({
                        value: keyOf(p),
                        text: rowText(p),
                    })),
                ]"
                @update:model-value="addRow"
            />
            <AddTask v-if="tasks && canBook" :from="from" @add="addTask" />
            <Button
                v-if="undo"
                variant="ghost"
                data-test="undo"
                @click="undoLast"
                >{{ $t('timesheets:undo') }}</Button
            >
            <p
                class="min-h-5 self-center text-sm text-muted-foreground"
                role="status"
                aria-live="polite"
                data-test="saved"
            >
                <template v-if="saved">{{ $t('timesheets:saved') }}</template>
            </p>
        </div>

        <div v-if="canBook && packages.length > 0" class="space-y-2">
            <Button
                v-if="anyDraft"
                data-test="submit-week"
                :disabled="handIn.processing"
                @click="submit"
                >{{ $t('timesheets:submit') }}</Button
            >
            <p
                v-else
                class="text-sm text-muted-foreground"
                data-test="submit-hint"
            >
                {{ $t('timesheets:submit_hint') }}
            </p>
            <InputError :message="refused.description ?? refused.date" />
            <!-- Below the button: a message that appears must not move what is about to be pressed. -->
            <ul
                v-if="wrong.length > 0"
                class="text-sm text-destructive"
                role="alert"
                data-test="not-stored"
            >
                <li v-for="line in wrong" :key="line.name + line.why">
                    <bdi>{{ line.name }}</bdi>{{ line.why }}
                </li>
            </ul>
            <p
                v-if="ownApproval"
                class="text-sm text-muted-foreground"
                data-test="own-approval"
            >
                {{ $t('timesheets:own_approval.hint') }}
                <Link :href="ownApproval" class="underline">{{
                    $t('timesheets:own_approval.link')
                }}</Link>
            </p>
        </div>
    </div>
</template>
