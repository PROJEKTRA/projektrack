<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { computed, reactive, ref, watch } from 'vue';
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

/*
 * S-0946: one day of the signed-in person with the timer. Every row books
 * the time of one work package on this day, as a cell of the week does.
 */

type Entry = {
    id: string;
    work_package_id: string;
    date: string;
    duration_minutes: number;
    billable_minutes: number;
    description: string | null;
    status: string;
    reject_reason: string | null;
    correction: boolean;
};
type Package = { id: string; code: string; name: string; project: string };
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

function load(): void {
    shown.value = [...new Set(props.entries.map((e) => e.work_package_id))];

    // Few packages: all of them at once, so nothing has to be added first.
    if (props.packages.length <= 8) {
        shown.value = props.packages.map((p) => p.id);
    }

    for (const k of Object.keys(rows)) {
        delete rows[k];
    }

    for (const p of props.packages) {
        const own = props.entries.filter((e) => e.work_package_id === p.id);
        const edit = own.find(
            (e) => ['draft', 'rejected'].includes(e.status) && !e.correction,
        );
        rows[p.id] = {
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
    props.packages.filter((p) => shown.value.includes(p.id)),
);
const addable = computed(() =>
    props.packages.filter(
        (p) => !shown.value.includes(p.id) && props.bookable.includes(p.id),
    ),
);
const total = computed(() =>
    Object.values(rows).reduce((sum, r) => sum + r.saved + r.fixed, 0),
);
const editable = (id: string) =>
    props.canBook &&
    !props.locked &&
    (!props.off?.away || (rows[id]?.saved ?? 0) > 0) &&
    props.bookable.includes(id);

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
            work_package_id: id,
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

const taken = ref<string[]>([]);
const open = computed(() =>
    (props.hints ?? []).filter(
        (h) => !taken.value.includes(h.text) && editable(h.work_package_id),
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
    if (!shown.value.includes(hint.work_package_id)) {
        shown.value.push(hint.work_package_id);
    }

    taken.value.push(hint.text);
    setNote(
        hint.work_package_id,
        [rows[hint.work_package_id].note, hint.text].filter(Boolean).join('; '),
    );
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
                <Button as-child variant="ghost"
                    ><Link
                        data-test="week-view"
                        :href="TimesheetController.index({ query: { date } })"
                        >{{ $t('timesheets:day.week') }}</Link
                    ></Button
                >
                <Button as-child variant="ghost"
                    ><Link :href="TimesheetController.calendar()">{{
                        $t('timesheets:calendar.open')
                    }}</Link></Button
                >
                <Button v-if="canBook" as-child variant="ghost"
                    ><Link
                        data-test="offline"
                        :href="OfflineController.page()"
                        >{{ $t('timesheets:offline.open') }}</Link
                    ></Button
                >
            </div>
        </div>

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
                    .filter((p) => bookable.includes(p.id))
                    .map((p) => ({
                        value: p.id,
                        text: `${p.project}: ${p.code} ${p.name}`,
                    }))
            "
        />

        <p v-if="packages.length === 0" class="text-muted-foreground">
            {{ $t('timesheets:day.empty') }}
        </p>
        <div v-else class="overflow-x-auto rounded-lg border">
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
                    <tr v-for="p in visible" :key="p.id" class="border-t">
                        <th
                            scope="row"
                            class="px-3 py-2 text-start align-top font-normal"
                        >
                            <span class="block font-medium"
                                ><bdi>{{ p.code }}</bdi>
                                <bdi>{{ p.name }}</bdi></span
                            >
                            <bdi class="text-xs text-muted-foreground">{{
                                p.project
                            }}</bdi>
                        </th>
                        <td class="w-28 px-3 py-2 text-end align-top">
                            <Input
                                v-model="rows[p.id].text"
                                inputmode="decimal"
                                class="h-9 text-center tabular-nums"
                                :class="
                                    rows[p.id].reason
                                        ? 'border-destructive'
                                        : ''
                                "
                                :data-test="`hours-${p.code}`"
                                :aria-label="
                                    $t('timesheets:cell_label', {
                                        package: p.name,
                                        date: formatDay(date),
                                    })
                                "
                                :aria-invalid="
                                    rows[p.id].error ? true : undefined
                                "
                                :disabled="!editable(p.id)"
                                @change="onChange(p.id)"
                            />
                            <span
                                v-if="rows[p.id].fixed"
                                class="text-xs text-muted-foreground tabular-nums"
                                :title="
                                    $t('timesheets:locked_value', {
                                        hours: formatHours(rows[p.id].fixed),
                                    })
                                "
                                >{{ formatHours(rows[p.id].fixed) }}</span
                            >
                        </td>
                        <td class="px-3 py-2 align-top">
                            <Input
                                v-model="rows[p.id].note"
                                dir="auto"
                                maxlength="10000"
                                :placeholder="$t('timesheets:note')"
                                :aria-label="$t('timesheets:note')"
                                :data-test="`note-${p.code}`"
                                :disabled="!editable(p.id)"
                                @change="rows[p.id].text && save(p.id)"
                            />
                            <NoteHelp
                                v-if="ai && editable(p.id)"
                                :note="rows[p.id].note"
                                @take="setNote(p.id, $event)"
                            />
                            <p
                                v-if="rows[p.id].error"
                                class="mt-1 text-sm text-destructive"
                                role="alert"
                            >
                                {{ rows[p.id].error }}
                            </p>
                            <p
                                v-if="rows[p.id].reason"
                                class="mt-1 text-sm text-destructive"
                            >
                                <bdi>{{
                                    $t('timesheets:rejected_note', {
                                        reason: rows[p.id].reason,
                                    })
                                }}</bdi>
                            </p>
                        </td>
                        <td
                            class="px-3 py-2 align-top"
                            :data-test="`status-${p.code}`"
                        >
                            {{
                                rows[p.id].statuses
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
                ...addable.map((p) => ({
                    value: p.id,
                    text: `${p.project}: ${p.code} ${p.name}`,
                })),
            ]"
            @update:model-value="addRow"
        />
    </div>
</template>
