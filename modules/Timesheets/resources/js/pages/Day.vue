<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import TimesheetTabs from '../components/TimesheetTabs.vue';
import { Head, Link, router } from '@inertiajs/vue3';
import { computed, onBeforeUnmount, reactive, ref, watch } from 'vue';
import OfflineController from '@/actions/Modules/Timesheets/Http/OfflineController';
import TimesheetController from '@/actions/Modules/Timesheets/Http/TimesheetController';
import Heading from '@/components/Heading.vue';
import SelectField from '@/components/SelectField.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { formatDay } from '@/i18n/formats';
import { t } from '@/i18n/strings';
import { formatHours, parseHours } from '@/lib/hours';
import { requestJson } from '@/lib/requestJson';
import NoteHelp from '../components/NoteHelp.vue';
import OfflineTime from '../components/OfflineTime.vue';
import RecurringLink from '../components/RecurringLink.vue';
import TimerBar from '../components/TimerBar.vue';
import { booked, keyOf, rowKey, rowText } from '../rows';
import type { Package } from '../rows';

/*
 * S-0946: one day of the signed-in person with the timer. Every row books
 * the time of one work package on this day, as a cell of the week does.
 */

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
type Row = {
    text: string;
    saved: number;
    note: string;
    fixed: number;
    statuses: string[];
    reason: string | null;
    error: string | null;
    busy: boolean;
};

const props = defineProps<{
    date: string;
    today: string;
    locked: boolean;
    /** Own absence or public holiday; an "away" day takes no new time. */
    off?: { label: string; away: boolean } | null;
    packages: Package[];
    bookable: string[];
    entries: Entry[];
    dayWarning: number;
    canBook: boolean;
    /** What the person did that day and has not booked. */
    hints?: { work_package_id: string; text: string }[];
    /** Whether AI may propose a clearer description. */
    ai?: boolean;
    /** Days a recurring booking proposes. */
    proposals?: number;
    timer: { work_package_id: string; started_at: string; name: string } | null;
}>();

defineOptions({
    layout: () => ({
        breadcrumbs: [
            { title: t('timesheets:title'), href: TimesheetController.index() },
            {
                title: t('timesheets:day.title'),
                href: TimesheetController.day(),
            },
        ],
    }),
});

const shown = ref<string[]>([]);
const rows = reactive<Record<string, Row>>({});
const adding = ref('');
// A quiet "saved" cue after a row is stored; it fades out by itself.
const saved = ref(false);
let savedTimer: number | undefined;
onBeforeUnmount(() => window.clearTimeout(savedTimer));

function load(): void {
    shown.value = [
        ...new Set(
            props.entries.map((e) => rowKey(e.work_package_id, e.job_role_id)),
        ),
    ];

    // Few packages: all of them at once, so nothing has to be added first.
    if (props.packages.length <= 8) {
        shown.value = props.packages.map(keyOf);
    }

    for (const k of Object.keys(rows)) {
        delete rows[k];
    }

    for (const p of props.packages) {
        const own = props.entries.filter(
            (e) => rowKey(e.work_package_id, e.job_role_id) === keyOf(p),
        );
        const edit = own.find(
            (e) => ['draft', 'rejected'].includes(e.status) && !e.correction,
        );
        rows[keyOf(p)] = {
            text: edit ? formatHours(edit.duration_minutes) : '',
            saved: edit?.duration_minutes ?? 0,
            note: edit?.description ?? '',
            fixed: own
                .filter((e) => e !== edit)
                .reduce((sum, e) => sum + e.duration_minutes, 0),
            statuses: [...new Set(own.map((e) => e.status))],
            reason: edit?.reject_reason ?? null,
            error: null,
            busy: false,
        };
    }
}

watch(() => props.entries, load, { immediate: true });

const visible = computed(() =>
    props.packages.filter((p) => shown.value.includes(keyOf(p))),
);
const addable = computed(() =>
    props.packages.filter(
        (p) =>
            !p.gone &&
            !shown.value.includes(keyOf(p)) &&
            props.bookable.includes(p.id),
    ),
);
const total = computed(() =>
    Object.values(rows).reduce((sum, r) => sum + r.saved + r.fixed, 0),
);
const editable = (id: string) =>
    props.canBook &&
    !props.locked &&
    (!props.off?.away || (rows[id]?.saved ?? 0) > 0) &&
    // A job taken away keeps its time open to change and takes no new one.
    (!props.packages.some((p) => p.gone && keyOf(p) === id) ||
        (rows[id]?.saved ?? 0) > 0) &&
    props.bookable.includes(booked(id).work_package_id);

function parse(text: string): number | null {
    return text.trim() === '' ? 0 : parseHours(text);
}

async function save(id: string): Promise<void> {
    const row = rows[id];
    const minutes = parse(row.text);

    // The longest local day; the server refuses more than the day has with its own message.
    if (minutes === null || minutes > 1560) {
        row.error = t('timesheets:invalid');

        return;
    }

    row.busy = true;
    const result = await requestJson<{ entry: Entry | null }>(
        'PUT',
        TimesheetController.book.url(),
        {
            ...booked(id),
            date: props.date,
            minutes,
            description: row.note || null,
        },
    );
    row.busy = false;

    if (!result.ok) {
        row.error = result.message ?? t('timesheets:save_failed');

        return;
    }

    row.error = null;
    row.reason = null;
    saved.value = true;
    window.clearTimeout(savedTimer);
    savedTimer = window.setTimeout(() => (saved.value = false), 4000);
    row.saved = minutes;
    row.text = minutes === 0 ? '' : formatHours(minutes);
    const others = row.statuses.filter(
        (s) => !['draft', 'rejected'].includes(s),
    );
    row.statuses = result.data.entry
        ? [...new Set([...others, result.data.entry.status])]
        : others;
}

function onChange(id: string): void {
    if (parse(rows[id].text) !== rows[id].saved) {
        void save(id);
    }
}

function addRow(id: string): void {
    if (id) {
        shown.value.push(id);
        adding.value = '';
    }
}

const rowOf = (packageId: string): string => {
    const p = props.packages.find((x) => x.id === packageId && !x.gone);

    return p ? keyOf(p) : rowKey(packageId);
};
const taken = ref<string[]>([]);
const open = computed(() =>
    (props.hints ?? []).filter(
        (h) =>
            !taken.value.includes(h.text) && editable(rowOf(h.work_package_id)),
    ),
);
const packageName = (id: string) => {
    const p = props.packages.find((x) => x.id === id);

    return p ? `${p.project}: ${p.code} ${p.name}` : '';
};

function setNote(id: string, text: string): void {
    rows[id].note = text;

    if (rows[id].text) {
        void save(id);
    }
}

/** The description goes into the row; the person adds the hours. */
function take(hint: { work_package_id: string; text: string }): void {
    const row = rowOf(hint.work_package_id);

    if (!shown.value.includes(row)) {
        shown.value.push(row);
    }

    taken.value.push(hint.text);
    setNote(row, [rows[row].note, hint.text].filter(Boolean).join('; '));
}

/** The day $offset days away, by the calendar and never by the clock. */
function shift(offset: number): string {
    const day = new Date(`${props.date}T00:00:00Z`);
    day.setUTCDate(day.getUTCDate() + offset);

    return day.toISOString().slice(0, 10);
}

function pick(event: Event): void {
    const value = (event.target as HTMLInputElement).value;

    if (/^\d{4}-\d{2}-\d{2}$/.test(value) && value !== props.date) {
        router.get(TimesheetController.day.url({ query: { date: value } }));
    }
}
</script>

<template>
    <Head :title="$t('timesheets:day.title')" />

    <div class="space-y-6 px-4 py-6">
        <div class="flex flex-wrap items-start justify-between gap-4">
            <Heading
                :title="$t('timesheets:day.title')"
                :description="$t('timesheets:day.description')"
            />
            <div class="flex flex-wrap items-center gap-2">
                <Button as-child variant="secondary"
                    ><Link
                        data-test="previous-day"
                        :href="
                            TimesheetController.day({
                                query: { date: shift(-1) },
                            })
                        "
                        >{{ $t('timesheets:day.previous') }}</Link
                    ></Button
                >
                <Button
                    as-child
                    :variant="date === today ? 'default' : 'secondary'"
                    ><Link :href="TimesheetController.day()">{{
                        $t('timesheets:day.today')
                    }}</Link></Button
                >
                <Button as-child variant="secondary"
                    ><Link
                        data-test="next-day"
                        :href="
                            TimesheetController.day({
                                query: { date: shift(1) },
                            })
                        "
                        >{{ $t('timesheets:day.next') }}</Link
                    ></Button
                >
                <Input
                    type="date"
                    class="w-auto"
                    :model-value="date"
                    :aria-label="$t('timesheets:day.pick')"
                    data-test="pick-day"
                    @change="pick"
                />
                <Button v-if="canBook" as-child variant="ghost"
                    ><Link
                        data-test="offline"
                        :href="OfflineController.page()"
                        >{{ $t('timesheets:offline.open') }}</Link
                    ></Button
                >
            </div>
        </div>
        <TimesheetTabs current="day" :date="date" />

        <p v-if="locked" class="text-sm text-muted-foreground" role="note">
            {{ $t('timesheets:day.locked') }}
        </p>

        <p v-if="off" class="text-sm" data-test="day-off">
            {{ $t('timesheets:day_off') }}: <bdi>{{ off.label }}</bdi>
        </p>

        <OfflineTime v-if="canBook" />

        <RecurringLink v-if="canBook" :proposals="proposals ?? 0" />

        <TimerBar
            v-if="canBook && (timer || bookable.length > 0)"
            :timer="timer"
            :day="date"
            :options="
                packages
                    .filter((p) => bookable.includes(p.id) && !p.gone)
                    .map((p) => ({ value: keyOf(p), text: rowText(p) }))
            "
        />

        <p v-if="packages.length === 0" class="text-muted-foreground">
            {{ $t('timesheets:day.empty') }}
        </p>
        <div v-else class="relative overflow-x-auto rounded-lg border">
            <table class="w-full text-sm">
                <caption
                    class="caption-top px-3 py-2 text-start font-medium"
                    data-test="day"
                >
                    <bdi>{{ formatDay(date) }}</bdi>
                </caption>
                <thead class="bg-muted/50 text-muted-foreground">
                    <tr>
                        <th
                            scope="col"
                            class="px-3 py-2 text-start font-medium"
                        >
                            {{ $t('timesheets:work_package') }}
                        </th>
                        <th scope="col" class="px-3 py-2 text-end font-medium">
                            {{ $t('timesheets:field.hours') }}
                        </th>
                        <th
                            scope="col"
                            class="px-3 py-2 text-start font-medium"
                        >
                            {{ $t('timesheets:field.note') }}
                        </th>
                        <th
                            scope="col"
                            class="px-3 py-2 text-start font-medium"
                        >
                            {{ $t('timesheets:field.status') }}
                        </th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="p in visible" :key="keyOf(p)" class="border-t">
                        <th
                            scope="row"
                            class="px-3 py-2 text-start align-top font-normal"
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
                        <td class="w-28 px-3 py-2 text-end align-top">
                            <Input
                                v-model="rows[keyOf(p)].text"
                                inputmode="decimal"
                                class="h-9 text-center tabular-nums"
                                :class="
                                    rows[keyOf(p)].reason
                                        ? 'border-destructive'
                                        : ''
                                "
                                :data-test="`hours-${p.code}`"
                                :aria-label="
                                    $t('timesheets:cell_label', {
                                        package: p.role
                                            ? `${p.name} · ${p.role}`
                                            : p.name,
                                        date: formatDay(date),
                                    })
                                "
                                :aria-invalid="
                                    rows[keyOf(p)].error ? true : undefined
                                "
                                :disabled="!editable(keyOf(p))"
                                @change="onChange(keyOf(p))"
                            />
                            <span
                                v-if="rows[keyOf(p)].fixed"
                                class="text-xs text-muted-foreground tabular-nums"
                                :title="
                                    $t('timesheets:locked_value', {
                                        hours: formatHours(
                                            rows[keyOf(p)].fixed,
                                        ),
                                    })
                                "
                                >{{ formatHours(rows[keyOf(p)].fixed) }}</span
                            >
                        </td>
                        <td class="px-3 py-2 align-top">
                            <Input
                                v-model="rows[keyOf(p)].note"
                                dir="auto"
                                maxlength="10000"
                                :placeholder="$t('timesheets:note')"
                                :aria-label="$t('timesheets:note')"
                                :data-test="`note-${p.code}`"
                                :disabled="!editable(keyOf(p))"
                                @change="rows[keyOf(p)].text && save(keyOf(p))"
                            />
                            <NoteHelp
                                v-if="ai && editable(keyOf(p))"
                                :note="rows[keyOf(p)].note"
                                @take="setNote(keyOf(p), $event)"
                            />
                            <p
                                v-if="rows[keyOf(p)].error"
                                class="mt-1 text-sm text-destructive"
                                role="alert"
                            >
                                {{ rows[keyOf(p)].error }}
                            </p>
                            <p
                                v-if="rows[keyOf(p)].reason"
                                class="mt-1 text-sm text-destructive"
                            >
                                <bdi>{{
                                    $t('timesheets:rejected_note', {
                                        reason: rows[keyOf(p)].reason,
                                    })
                                }}</bdi>
                            </p>
                        </td>
                        <td
                            class="px-3 py-2 align-top"
                            :data-test="`status-${p.code}`"
                        >
                            {{
                                rows[keyOf(p)].statuses
                                    .map((s) => $t(`timesheets:status.${s}`))
                                    .join(', ')
                            }}
                        </td>
                    </tr>
                </tbody>
                <tfoot class="border-t font-medium">
                    <tr>
                        <th scope="row" class="px-3 py-2 text-start">
                            {{ $t('timesheets:day.total') }}
                        </th>
                        <td
                            class="px-3 py-2 text-end tabular-nums"
                            :class="
                                total > dayWarning ? 'text-destructive' : ''
                            "
                            :title="
                                total > dayWarning
                                    ? $t('timesheets:long_day', {
                                          hours: formatHours(dayWarning),
                                      })
                                    : undefined
                            "
                            data-test="day-total"
                        >
                            {{ formatHours(total) }}
                        </td>
                        <td colspan="2"></td>
                    </tr>
                </tfoot>
            </table>
        </div>

        <p
            v-if="packages.length > 0"
            class="min-h-5 text-sm text-muted-foreground"
            role="status"
            aria-live="polite"
            data-test="saved"
        >
            <template v-if="saved">{{ $t('timesheets:saved') }}</template>
        </p>

        <section v-if="open.length > 0" class="space-y-2" data-test="hints">
            <h2 class="font-medium">{{ $t('timesheets:hints.title') }}</h2>
            <p class="text-sm text-muted-foreground">
                {{ $t('timesheets:hints.description') }}
            </p>
            <ul class="divide-y rounded-lg border text-sm">
                <li
                    v-for="h in open"
                    :key="h.text"
                    class="flex flex-wrap items-center justify-between gap-2 p-3"
                >
                    <span class="min-w-0">
                        <bdi class="block">{{ h.text }}</bdi>
                        <bdi class="text-muted-foreground">{{
                            packageName(h.work_package_id)
                        }}</bdi>
                    </span>
                    <Button size="sm" variant="secondary" @click="take(h)">{{
                        $t('timesheets:hints.take')
                    }}</Button>
                </li>
            </ul>
        </section>

        <SelectField
            v-if="addable.length > 0 && canBook && !locked"
            v-model="adding"
            name="add"
            :label="$t('timesheets:add_row')"
            :errors="{}"
            :options="[
                { value: '', text: '' },
                ...addable.map((p) => ({ value: keyOf(p), text: rowText(p) })),
            ]"
            @update:model-value="addRow"
        />
    </div>
</template>
