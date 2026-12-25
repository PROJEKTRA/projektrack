<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import SelectField from '@/components/SelectField.vue';
import { formatDay, formatNumber, formatPlain } from '@/i18n/formats';
import { t } from '@/i18n/strings';
import { niceMax } from '@/lib/chart';
import { dots } from '../flow';
import type { Dot, Stage } from '../flow';

/*
 * BL-090: how many tasks stood in each stage at the end of each week, and how
 * long each finished one took. Both can be read as a table.
 */
const props = defineProps<{ stages: Stage[]; points: Dot[] }>();

// Three categorical colours, checked for colour blindness in light and dark.
const PARTS = [
    { key: 'done', fill: 'bg-[#257de0] dark:bg-[#338ced]' },
    { key: 'in_progress', fill: 'bg-[#f47230] dark:bg-[#e76624]' },
    { key: 'todo', fill: 'bg-[#1baf7a] dark:bg-[#199e70]' },
] as const;

const total = (s: Stage) => s.todo + s.in_progress + s.done;
const said = (s: Stage) =>
    PARTS.map((p) => `${t(`work:category.${p.key}`)}: ${s[p.key]}`).join(', ');
const most = computed(() => Math.max(1, ...props.stages.map(total)));
const asTable = ref(false);

const from = ref<'lead_days' | 'cycle_days'>('lead_days');
// The frame follows the width of the box, so the text keeps its size.
const W = ref(600);
const box = ref<HTMLElement | null>(null);
let observer: ResizeObserver | null = null;

watch(box, (now) => {
    observer?.disconnect();

    if (now && typeof ResizeObserver !== 'undefined') {
        observer = new ResizeObserver(([entry]) => {
            W.value = Math.max(
                280,
                Math.round(entry?.contentRect.width ?? 600),
            );
        });
        observer.observe(now);
    }
});
onBeforeUnmount(() => observer?.disconnect());
const H = 220;
const PAD = { top: 10, bottom: 24, start: 36, end: 12 };
const plotH = H - PAD.top - PAD.bottom;
const top = computed(() =>
    niceMax(Math.max(1, ...props.points.map((p) => p[from.value] ?? 0)), 1),
);
const y = (v: number) => H - PAD.bottom - (v / top.value) * plotH;
const placed = computed(() =>
    dots(props.points, from.value, props.stages[0]?.week ?? '', top.value, {
        x: PAD.start,
        y: PAD.top,
        width: W.value - PAD.start - PAD.end,
        height: plotH,
    }),
);
const active = ref<number | null>(null);
const shown = computed(() =>
    active.value === null ? null : (placed.value[active.value] ?? null),
);
const today = new Date().toLocaleDateString('sv');
const days = (n: number) => formatNumber(n, Number.isInteger(n) ? 0 : 1);
</script>

<template>
    <div class="space-y-6">
        <figure class="space-y-2" data-test="stages">
            <figcaption
                class="flex flex-wrap items-center justify-between gap-2"
            >
                <h3 class="text-sm font-medium">
                    {{ $t('work:flow.stages') }}
                </h3>
                <button
                    type="button"
                    class="text-sm text-muted-foreground underline"
                    :aria-pressed="asTable"
                    data-test="stages-table"
                    @click="asTable = !asTable"
                >
                    {{ $t(asTable ? 'work:flow.chart' : 'work:flow.table') }}
                </button>
            </figcaption>
            <ul class="flex flex-wrap gap-x-4 text-sm text-muted-foreground">
                <li
                    v-for="p in PARTS"
                    :key="p.key"
                    class="inline-flex items-center gap-1"
                >
                    <span class="size-2.5 rounded-sm" :class="p.fill" />{{
                        $t(`work:category.${p.key}`)
                    }}
                </li>
            </ul>
            <div v-if="asTable" class="relative overflow-x-auto">
                <table class="w-full text-sm">
                    <thead class="text-muted-foreground">
                        <tr class="border-b">
                            <th class="py-1 text-start font-medium" scope="col">
                                {{ $t('work:flow.week') }}
                            </th>
                            <th
                                v-for="p in PARTS"
                                :key="p.key"
                                class="py-1 text-end font-medium"
                                scope="col"
                            >
                                {{ $t(`work:category.${p.key}`) }}
                            </th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr
                            v-for="s in stages"
                            :key="s.week"
                            class="border-b last:border-0"
                        >
                            <th class="py-1 text-start font-normal" scope="row">
                                {{ formatDay(s.week) }}
                            </th>
                            <td
                                v-for="p in PARTS"
                                :key="p.key"
                                class="py-1 text-end tabular-nums"
                            >
                                {{ formatPlain(s[p.key]) }}
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <ul v-else class="space-y-1 text-sm">
                <li
                    v-for="s in stages"
                    :key="s.week"
                    class="flex items-center gap-2"
                    :title="said(s)"
                >
                    <span class="w-24 shrink-0 text-muted-foreground">{{
                        formatDay(s.week)
                    }}</span>
                    <span class="flex min-w-0 flex-1" aria-hidden="true">
                        <span
                            class="flex h-3 gap-0.5 overflow-hidden rounded-sm"
                            :style="{ width: `${(total(s) / most) * 100}%` }"
                        >
                            <template v-for="p in PARTS" :key="p.key">
                                <span
                                    v-if="s[p.key] > 0"
                                    :class="p.fill"
                                    :style="{ flexGrow: s[p.key] }"
                                />
                            </template>
                        </span>
                    </span>
                    <span
                        class="w-8 shrink-0 text-end tabular-nums"
                        aria-hidden="true"
                        >{{ formatPlain(total(s)) }}</span
                    >
                    <span class="sr-only">{{ said(s) }}</span>
                </li>
            </ul>
        </figure>

        <figure v-if="points.length > 0" class="space-y-2" data-test="scatter">
            <figcaption class="flex flex-wrap items-end justify-between gap-2">
                <h3 class="text-sm font-medium">
                    {{ $t('work:flow.scatter') }}
                </h3>
                <SelectField
                    v-model="from"
                    class="w-full sm:w-56"
                    name="measure"
                    :label="$t('work:flow.measure')"
                    :errors="{}"
                    :options="[
                        {
                            value: 'lead_days',
                            text: $t('work:flow.from_created'),
                        },
                        {
                            value: 'cycle_days',
                            text: $t('work:flow.from_started'),
                        },
                    ]"
                />
            </figcaption>
            <div ref="box" class="relative" dir="ltr">
                <svg
                    :viewBox="`0 0 ${W} ${H}`"
                    class="block w-full"
                    role="img"
                    :aria-label="$t('work:flow.scatter')"
                >
                    <g class="text-[11px]">
                        <template v-for="v in [0, top / 2, top]" :key="v">
                            <line
                                :x1="PAD.start"
                                :x2="W - PAD.end"
                                :y1="y(v)"
                                :y2="y(v)"
                                class="stroke-border"
                            />
                            <text
                                :x="PAD.start - 6"
                                :y="y(v) + 3"
                                text-anchor="end"
                                class="fill-muted-foreground"
                            >
                                {{ days(v) }}
                            </text>
                        </template>
                        <text
                            :x="PAD.start"
                            :y="H - 8"
                            class="fill-muted-foreground"
                        >
                            {{ formatDay(stages[0]?.week ?? today) }}
                        </text>
                        <text
                            :x="W - PAD.end"
                            :y="H - 8"
                            text-anchor="end"
                            class="fill-muted-foreground"
                        >
                            {{ formatDay(today) }}
                        </text>
                    </g>
                    <circle
                        v-for="(p, i) in placed"
                        :key="p.key"
                        :cx="p.x"
                        :cy="p.y"
                        r="5"
                        class="fill-[#257de0] stroke-card dark:fill-[#338ced]"
                        stroke-width="1.5"
                        @mouseenter="active = i"
                        @mouseleave="active = null"
                    />
                </svg>
                <div
                    v-if="shown"
                    class="pointer-events-none absolute inset-x-0 top-0 z-10 mx-auto w-fit max-w-full rounded-md border bg-popover px-2 py-1 text-xs text-popover-foreground shadow"
                >
                    <bdi>{{ shown.key }}</bdi> <bdi>{{ shown.title }}</bdi>:
                    <bdi>{{ days(shown.value) }}</bdi>
                </div>
            </div>
            <details class="text-sm">
                <summary class="cursor-pointer text-muted-foreground">
                    {{ $t('work:flow.table') }}
                </summary>
                <ul class="mt-2 max-h-64 space-y-1 overflow-y-auto">
                    <li
                        v-for="p in points"
                        :key="p.key"
                        class="flex flex-wrap gap-x-2"
                    >
                        <span class="text-muted-foreground">{{
                            formatDay(p.day)
                        }}</span>
                        <bdi>{{ p.key }}</bdi>
                        <bdi class="min-w-0 break-words">{{ p.title }}</bdi>
                        <span class="ms-auto tabular-nums">{{
                            p[from] === null
                                ? $t('work:flow.no_start')
                                : days(p[from]!)
                        }}</span>
                    </li>
                </ul>
            </details>
        </figure>
    </div>
</template>
