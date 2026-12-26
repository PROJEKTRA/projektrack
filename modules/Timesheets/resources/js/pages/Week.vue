<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { ChevronLeft, ChevronRight, Clock } from '@lucide/vue';
import TimesheetTabs from '../components/TimesheetTabs.vue';
import { Head, Link, useForm } from '@inertiajs/vue3';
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
import { formatHours, parseHours } from '@/lib/hours';
import { requestJson } from '@/lib/requestJson';
import { noteKeys } from '@/lib/shortcuts';
import RecurringLink from '../components/RecurringLink.vue';
import TimerBar from '../components/TimerBar.vue';
import { booked, keyOf, rowKey, rowText } from '../rows';
import type { Package } from '../rows';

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
};
type Cell = {
    text: string;
    saved: number;
    note: string;
    fixed: number;
    reason: string | null;
    error: string | null;
    busy: boolean;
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
const undo = ref<{ key: string; minutes: number; note: string } | null>(null);
// A quiet "saved" cue after a cell is stored; it fades out by itself.
const saved = ref(false);
let savedTimer: number | undefined;
onBeforeUnmount(() => window.clearTimeout(savedTimer));

const key = (row: string, date: string) => `${row}|${date}`;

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
            const own = props.entries.filter(
                (e) =>
                    rowKey(e.work_package_id, e.job_role_id) === keyOf(p) &&
                    e.date === day.date,
            );
            const edit = own.find(
                (e) =>
                    ['draft', 'rejected'].includes(e.status) && !e.correction,
            );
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

    undo.value = null;
    selected.value = null;
}

watch(() => props.entries, load, { immediate: true });

const shown = computed(() =>
    props.packages.filter((p) => rows.value.includes(keyOf(p))),
);
const addable = computed(() =>
    props.packages.filter((p) => !rows.value.includes(keyOf(p))),
);
const minutesOf = (c: Cell | undefined) => (c ? c.saved + c.fixed : 0);
const dayTotal = (date: string) =>
    props.packages.reduce(
        (sum, p) => sum + minutesOf(cells[key(keyOf(p), date)]),
        0,
    );
const rowTotal = (id: string) =>
    props.days.reduce((sum, d) => sum + minutesOf(cells[key(id, d.date)]), 0);
const weekTotal = computed(() =>
    props.days.reduce((sum, d) => sum + dayTotal(d.date), 0),
);
const handIn = useForm({});
const refused = computed(
    () => handIn.errors as Record<string, string | undefined>,
);
const anyDraft = computed(() => Object.values(cells).some((c) => c.saved > 0));

function parse(text: string): number | null {
    return text.trim() === '' ? 0 : parseHours(text);
}

async function save(k: string, keepUndo = true): Promise<void> {
    const cell = cells[k];
    const minutes = parse(cell.text);

    // The longest local day; the server refuses more than the day has with its own message.
    if (minutes === null || minutes > 1560) {
        cell.error = t('timesheets:invalid');

        return;
    }

    const [row, date] = k.split('|');
    const before = { key: k, minutes: cell.saved, note: cell.note };
    cell.busy = true;
    const result = await requestJson<{ entry: Entry | null }>(
        'PUT',
        TimesheetController.book.url(),
        {
            ...booked(row),
            date,
            minutes,
            description: cell.note || null,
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

    if (keepUndo && before.minutes !== minutes) {
        undo.value = before;
    }

    cell.saved = minutes;
    cell.text = minutes === 0 ? '' : formatHours(minutes);
    saved.value = true;
    window.clearTimeout(savedTimer);
    savedTimer = window.setTimeout(() => (saved.value = false), 4000);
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
        cells[last.key].text = last.minutes ? formatHours(last.minutes) : '';
        cells[last.key].note = last.note;
        await save(last.key, false);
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

function week(offset: number): string {
    const day = new Date(`${props.from}T00:00:00Z`);
    day.setUTCDate(day.getUTCDate() + offset * 7);

    return day.toISOString().slice(0, 10);
}

const current = computed(() => (selected.value ? cells[selected.value] : null));

// The note opens below the table: bring it into view, the keyboard may cover it.
const noteBox = useTemplateRef<HTMLElement>('noteBox');
watch(selected, async (k, was) => {
    // Only when the note opens, not at every step of the arrow keys.
    if (k && !was) {
        await nextTick();
        noteBox.value?.scrollIntoView?.({ block: 'nearest' });
    }
});
</script>

<template>
    <Head :title="$t('timesheets:title')" />

    <div class="space-y-6 px-4 py-6">
        <div class="flex flex-wrap items-start justify-between gap-4">
            <Heading
                :title="$t('timesheets:title')"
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
                    <tr
                        v-for="(p, r) in shown"
                        :key="keyOf(p)"
                        class="border-t"
                    >
                        <th
                            scope="row"
                            class="px-3 py-2 text-start font-normal"
                        >
                            <span class="block font-medium"
                                ><bdi>{{ p.code }}</bdi
                                >{{ ' ' }} <bdi>{{ p.name }}</bdi></span
                            >
                            <bdi class="text-xs text-muted-foreground">{{
                                p.project
                            }}</bdi>
                            <bdi
                                v-if="p.role"
                                class="block text-xs font-medium"
                                data-test="row-role"
                                >{{ p.role }}</bdi
                            >
                        </th>
                        <td
                            v-for="(day, c) in days"
                            :key="day.date"
                            class="min-w-20 px-1 py-2 text-center"
                        >
                            <Input
                                v-model="cells[key(keyOf(p), day.date)].text"
                                inputmode="decimal"
                                class="h-9 text-center tabular-nums"
                                :class="
                                    cells[key(keyOf(p), day.date)].reason
                                        ? 'border-destructive'
                                        : ''
                                "
                                :data-cell="`${r}-${c}`"
                                :data-test="`cell-${p.code}-${day.date}`"
                                :aria-label="
                                    $t('timesheets:cell_label', {
                                        package: p.role
                                            ? `${p.name} · ${p.role}`
                                            : p.name,
                                        date: formatDay(day.date),
                                    })
                                "
                                :aria-invalid="
                                    cells[key(keyOf(p), day.date)].error
                                        ? true
                                        : undefined
                                "
                                :disabled="
                                    !canBook ||
                                    day.locked ||
                                    ((day.off?.away || p.gone) &&
                                        !cells[key(keyOf(p), day.date)]
                                            .saved) ||
                                    !bookable.includes(p.id)
                                "
                                @focus="selected = key(keyOf(p), day.date)"
                                @change="onChange(key(keyOf(p), day.date))"
                                @keydown="onKey($event, r, c)"
                            />
                            <span
                                v-if="cells[key(keyOf(p), day.date)].fixed"
                                class="text-xs text-muted-foreground tabular-nums"
                                :title="
                                    $t('timesheets:locked_value', {
                                        hours: formatHours(
                                            cells[key(keyOf(p), day.date)]
                                                .fixed,
                                        ),
                                    })
                                "
                                >{{
                                    formatHours(
                                        cells[key(keyOf(p), day.date)].fixed,
                                    )
                                }}</span
                            >
                        </td>
                        <td class="px-3 py-2 text-end tabular-nums">
                            {{ formatHours(rowTotal(keyOf(p))) }}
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
                v-model="current.note"
                dir="auto"
                maxlength="10000"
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
                @click="
                    handIn
                        .transform(() => ({ date: from }))
                        .post(TimesheetController.submit.url())
                "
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
