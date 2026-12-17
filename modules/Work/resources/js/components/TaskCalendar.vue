<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { Link, router } from '@inertiajs/vue3';
import { ChevronLeft, ChevronRight } from '@lucide/vue';
import { computed, ref } from 'vue';
import { toast } from 'vue-sonner';
import IssueController from '@/actions/Modules/Work/Http/IssueController';
import { Button } from '@/components/ui/button';
import { formatDay, formatMonth } from '@/i18n/formats';
import { t } from '@/i18n/strings';
import { dayNumber, dayText, weekday } from '@/lib/gantt';
import { useTouchDrag } from '@/lib/touch';
import type { Row } from '../types';

/** The tasks of a month on the day they are due (PRD-VIEW-01). */
const props = defineProps<{
    rows: Row[];
    month: string;
    today: string;
    editable: string[];
}>();
const emit = defineEmits<{ month: [month: string] }>();

const weeks = computed(() => {
    const first = dayNumber(`${props.month}-01`);
    const start = first - weekday(first);
    const list: { day: string; inside: boolean; rows: Row[] }[][] = [];

    for (
        let at = start;
        at === start || dayText(at).startsWith(props.month);
        at += 7
    ) {
        list.push(
            Array.from({ length: 7 }, (_, i) => {
                const day = dayText(at + i);

                return {
                    day,
                    inside: day.startsWith(props.month),
                    rows: props.rows.filter((r) => r.due_date === day),
                };
            }),
        );
    }

    return list;
});

function other(by: number): void {
    const [year, month] = props.month.split('-').map(Number);
    emit(
        'month',
        new Date(Date.UTC(year ?? 2026, (month ?? 1) - 1 + by, 1))
            .toISOString()
            .slice(0, 7),
    );
}

const held = ref<Row | null>(null);
const may = (r: Row) => props.editable.includes(r.project_id);
/* The day under a carried finger. */
const over = ref<string | null>(null);

function drop(day: string): void {
    const row = held.value;
    held.value = null;

    if (row && row.due_date !== day) {
        router.patch(
            IssueController.update.url(row.id),
            { due_date: day, version: row.version },
            {
                preserveScroll: true,
                preserveState: true,
                onError: (e) => void toast.error(Object.values(e)[0] ?? ''),
            },
        );
    }
}

// The same with a finger: press and hold a task, then drag it (tablet).
const touch = useTouchDrag({
    start: (id) => (held.value = props.rows.find((r) => r.id === id) ?? null),
    over: (day) => (over.value = day),
    drop: (day) => {
        if (day) {
            drop(day);
        } else {
            held.value = null;
        }
    },
});
</script>

<template>
    <div class="space-y-3">
        <div class="flex items-center gap-2">
            <Button
                size="icon"
                variant="outline"
                :aria-label="$t('work:calendar.before')"
                data-test="month-before"
                @click="other(-1)"
                ><ChevronLeft class="rtl:rotate-180" aria-hidden="true"
            /></Button>
            <h2 class="min-w-24 text-center font-medium" aria-live="polite">
                <bdi>{{ formatMonth(month) }}</bdi>
            </h2>
            <Button
                size="icon"
                variant="outline"
                :aria-label="$t('work:calendar.after')"
                data-test="month-after"
                @click="other(1)"
                ><ChevronRight class="rtl:rotate-180" aria-hidden="true"
            /></Button>
        </div>
        <div class="relative overflow-x-auto rounded-lg border">
            <table class="w-full min-w-[56rem] table-fixed text-sm md:min-w-0">
                <thead>
                    <tr class="border-b text-muted-foreground">
                        <th
                            v-for="d in 7"
                            :key="d"
                            scope="col"
                            class="p-2 text-start font-medium"
                        >
                            {{ $t(`work:calendar.weekday.${d}`) }}
                        </th>
                    </tr>
                </thead>
                <tbody>
                    <tr
                        v-for="(week, i) in weeks"
                        :key="i"
                        class="border-b last:border-0"
                    >
                        <td
                            v-for="d in week"
                            :key="d.day"
                            class="h-28 border-e p-1 align-top last:border-e-0"
                            :class="[
                                d.inside ? '' : 'bg-muted/50',
                                over === d.day ? 'ring-2 ring-ring' : '',
                            ]"
                            :data-cell="d.day"
                            :data-test="`day-${d.day}`"
                            @dragover.prevent
                            @drop.prevent="drop(d.day)"
                        >
                            <time
                                :datetime="d.day"
                                :title="formatDay(d.day)"
                                class="inline-block min-w-6 rounded px-1 text-xs"
                                :class="
                                    d.day === today
                                        ? 'bg-primary text-primary-foreground'
                                        : 'text-muted-foreground'
                                "
                                :aria-current="
                                    d.day === today ? 'date' : undefined
                                "
                                >{{ Number(d.day.slice(8)) }}</time
                            >
                            <ul class="mt-1 space-y-1">
                                <li v-for="r in d.rows" :key="r.id">
                                    <Link
                                        :href="IssueController.show(r.id)"
                                        class="block truncate rounded border-s-4 bg-accent px-1.5 py-1 text-xs hover:underline focus-visible:ring-[3px] focus-visible:ring-ring focus-visible:outline-hidden pointer-coarse:select-none pointer-coarse:[-webkit-touch-callout:none]"
                                        :class="
                                            r.category === 'done'
                                                ? 'border-success-solid line-through'
                                                : r.due_date !== null &&
                                                    r.due_date < today
                                                  ? 'border-danger'
                                                  : 'border-primary'
                                        "
                                        :title="`${r.key} ${r.title}`"
                                        :data-card="r.id"
                                        :draggable="may(r)"
                                        @dragstart="
                                            touch.holding()
                                                ? $event.preventDefault()
                                                : (held = r)
                                        "
                                        @dragend="held = null"
                                        @touchstart.passive="
                                            may(r) && touch.begin($event, r.id)
                                        "
                                        @touchmove="touch.move($event)"
                                        @touchend="touch.end($event)"
                                        @touchcancel="
                                            touch.cancel();
                                            held = null;
                                        "
                                        @contextmenu="
                                            touch.holding() &&
                                            $event.preventDefault()
                                        "
                                        ><bdi>{{
                                            `${r.key} ${r.title}`
                                        }}</bdi></Link
                                    >
                                </li>
                            </ul>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
        <p class="text-sm text-muted-foreground">
            {{ t('work:calendar.hint') }}
        </p>
    </div>
</template>
