<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import {
    formatDay,
    formatMoney,
    formatMonth,
    formatsLocale,
} from '@/i18n/formats';
import { t } from '@/i18n/strings';
import type { Chart } from '@/lib/chart';
import { axisEnds, hoursMinutes, stackTotals } from '@/lib/chart';

const props = defineProps<{ chart: Chart }>();

// Columns in a fixed frame; the SVG scales with the card.
// The frame follows the width of the card, so the text keeps its size.
const W = ref(600);
const H = 220;
const box = ref<HTMLElement | null>(null);
let observer: ResizeObserver | null = null;

onMounted(() => {
    if (box.value && typeof ResizeObserver !== 'undefined') {
        observer = new ResizeObserver(([entry]) => {
            W.value = Math.max(
                280,
                Math.round(entry?.contentRect.width ?? 600),
            );
        });
        observer.observe(box.value);
    }
});
onBeforeUnmount(() => observer?.disconnect());
// Room at the end for half of the last date label.
const PAD = { top: 12, bottom: 28, start: 56, end: 36 };
const BAR = 24;
const GAP = 2;
// Categorical slots 1 and 2, light and dark, checked for colour blindness and contrast.
const FILLS = [
    'fill-[#257de0] dark:fill-[#338ced]',
    'fill-[#f47230] dark:fill-[#e76624]',
];
const SWATCHES = [
    'bg-[#257de0] dark:bg-[#338ced]',
    'bg-[#f47230] dark:bg-[#e76624]',
];

const totals = computed(() => stackTotals(props.chart));
const unit = computed(() =>
    props.chart.unit === 'minutes'
        ? 60
        : 10 **
          (new Intl.NumberFormat('en', {
              style: 'currency',
              currency: props.chart.currency ?? 'EUR',
          }).resolvedOptions().maximumFractionDigits ?? 2),
);
// What stands above the line and what hangs below it, of the largest column each.
const stack = (sign: 1 | -1) =>
    Math.max(
        0,
        ...props.chart.labels.map((_, i) =>
            props.chart.series.reduce(
                (sum, s) => sum + Math.max(0, sign * (s.values[i] ?? 0)),
                0,
            ),
        ),
    );
const ends = computed(() => axisEnds(stack(1), stack(-1), unit.value));
const plotH = H - PAD.top - PAD.bottom;
const slot = computed(
    () =>
        (W.value - PAD.start - PAD.end) /
        Math.max(1, props.chart.labels.length),
);
const scale = computed(() => plotH / (ends.value.top + ends.value.low));
const y = (v: number) => PAD.top + (ends.value.top - v) * scale.value;
const ticks = computed(() => {
    const { top, low, step } = ends.value;

    return Array.from(
        { length: Math.round((top + low) / step) + 1 },
        (_, i) => i * step - low,
    );
});

function value(v: number): string {
    return props.chart.unit === 'minutes'
        ? hoursMinutes(v)
        : formatMoney(v, props.chart.currency ?? 'EUR');
}

function axis(v: number): string {
    // Whole hours or whole major units on the axis; the tooltip has the exact value.
    return new Intl.NumberFormat(formatsLocale(), {
        notation: Math.abs(v) / unit.value >= 10000 ? 'compact' : 'standard',
        maximumFractionDigits: 0,
    }).format(v / unit.value);
}

function label(l: string): string {
    return /^\d{4}-\d{2}-\d{2}$/.test(l) ? formatDay(l) : formatMonth(l);
}

type Segment = { series: number; d: string };

/** Stacked from the line of zero, up or down; a 2px gap between parts, the outer one rounded. */
const columns = computed(() =>
    props.chart.labels.map((l, i) => {
        const x = PAD.start + i * slot.value + (slot.value - BAR) / 2;
        const segments: Segment[] = [];

        for (const sign of [1, -1]) {
            const parts = props.chart.series
                .map((s, n) => ({ n, v: sign * (s.values[i] ?? 0) }))
                .filter((p) => p.v > 0);
            let base = y(0);

            parts.forEach((p, k) => {
                const h = p.v * scale.value - (k > 0 ? GAP : 0);
                const from = base - sign * (k > 0 ? GAP : 0);
                const tip = from - sign * Math.max(h, 1);
                const r =
                    k === parts.length - 1
                        ? Math.min(4, Math.abs(from - tip))
                        : 0;
                const turn = tip + sign * r;
                segments.push({
                    series: p.n,
                    d: `M${x},${from}V${turn}Q${x},${tip} ${x + r},${tip}H${x + BAR - r}Q${x + BAR},${tip} ${x + BAR},${turn}V${from}Z`,
                });
                base = tip;
            });
        }

        return { label: l, i, x, segments };
    }),
);

// A chart without a single figure shows words, not an empty axis.
const empty = computed(() => totals.value.every((v) => v === 0));

const active = ref<number | null>(null);
const table = ref(false);
// A date label needs about 64 pixels; the others stay in the tooltip and the table.
const labelEvery = computed(() => Math.max(1, Math.ceil(64 / slot.value)));
</script>

<template>
    <section
        ref="box"
        class="rounded-xl border bg-card p-4"
        :data-test="`chart-${chart.key}`"
    >
        <div class="flex flex-wrap items-center justify-between gap-2">
            <h2 class="font-medium">
                <Link
                    v-if="chart.href"
                    :href="chart.href"
                    class="hover:underline pointer-coarse:inline-block pointer-coarse:py-0.5"
                    >{{ $t(chart.title) }}</Link
                >
                <template v-else>{{ $t(chart.title) }}</template>
            </h2>
            <div class="flex flex-wrap items-center gap-3 text-sm">
                <span
                    v-for="(s, n) in chart.series.length > 1
                        ? chart.series
                        : []"
                    :key="s.label"
                    class="inline-flex items-center gap-1 text-muted-foreground"
                    ><span class="size-2.5 rounded-sm" :class="SWATCHES[n]" />{{
                        $t(s.label)
                    }}</span
                >
                <button
                    v-if="!empty"
                    type="button"
                    class="text-link underline-offset-4 hover:underline pointer-coarse:py-1"
                    :aria-pressed="table"
                    data-test="chart-table-toggle"
                    @click="table = !table"
                >
                    {{
                        table
                            ? $t('core:dashboard.chart_show')
                            : $t('core:dashboard.chart_table')
                    }}
                </button>
            </div>
        </div>

        <div
            v-if="empty"
            class="mt-3 space-y-2 text-sm text-muted-foreground"
            data-test="chart-empty"
        >
            <p>{{ $t('core:dashboard.chart_empty') }}</p>
            <Link
                v-if="chart.href"
                :href="chart.href"
                class="inline-block text-link underline-offset-4 hover:underline pointer-coarse:py-1"
                >{{
                    $t('core:dashboard.chart_empty_open', {
                        title: $t(chart.title),
                    })
                }}</Link
            >
        </div>

        <table
            v-else-if="table"
            class="mt-3 w-full text-sm"
            data-test="chart-table"
        >
            <thead>
                <tr class="text-muted-foreground">
                    <th scope="col" class="py-1 text-start font-medium">
                        {{ $t('core:dashboard.chart_period') }}
                    </th>
                    <th
                        v-for="s in chart.series"
                        :key="s.label"
                        scope="col"
                        class="py-1 text-end font-medium"
                    >
                        {{ $t(s.label) }}
                    </th>
                </tr>
            </thead>
            <tbody>
                <tr v-for="(l, i) in chart.labels" :key="l" class="border-t">
                    <th scope="row" class="py-1 text-start font-normal">
                        {{ label(l) }}
                    </th>
                    <td
                        v-for="s in chart.series"
                        :key="s.label"
                        class="py-1 text-end tabular-nums"
                    >
                        <bdi>{{ value(s.values[i] ?? 0) }}</bdi>
                    </td>
                </tr>
            </tbody>
        </table>

        <div v-else class="relative mt-3" dir="ltr">
            <svg
                :viewBox="`0 0 ${W} ${H}`"
                class="block w-full"
                role="img"
                :aria-label="$t(chart.title)"
            >
                <g class="text-[11px]">
                    <template v-for="v in ticks" :key="v">
                        <line
                            :x1="PAD.start"
                            :x2="W - PAD.end"
                            :y1="y(v)"
                            :y2="y(v)"
                            :class="
                                v === 0 && ends.low > 0
                                    ? 'stroke-muted-foreground'
                                    : 'stroke-border'
                            "
                            :data-test="v === 0 ? 'chart-zero' : undefined"
                            stroke-width="1"
                        />
                        <text
                            :x="PAD.start - 6"
                            :y="y(v) + 3"
                            text-anchor="end"
                            class="fill-muted-foreground"
                        >
                            {{ axis(v) }}
                        </text>
                    </template>
                    <text
                        v-for="c in columns"
                        v-show="
                            c.i % labelEvery ===
                            (chart.labels.length - 1) % labelEvery
                        "
                        :key="`l-${c.label}`"
                        :x="c.x + BAR / 2"
                        :y="H - 8"
                        text-anchor="middle"
                        class="fill-muted-foreground"
                    >
                        {{ label(c.label) }}
                    </text>
                </g>
                <g
                    v-for="c in columns"
                    :key="c.label"
                    tabindex="0"
                    class="outline-none"
                    :aria-label="`${label(c.label)}: ${chart.series.map((s) => `${t(s.label)} ${value(s.values[c.i] ?? 0)}`).join(', ')}`"
                    @mouseenter="active = c.i"
                    @mouseleave="active = null"
                    @focus="active = c.i"
                    @blur="active = null"
                >
                    <rect
                        :x="PAD.start + c.i * slot"
                        :y="PAD.top"
                        :width="slot"
                        :height="plotH"
                        :class="
                            active === c.i ? 'fill-muted' : 'fill-transparent'
                        "
                    />
                    <path
                        v-for="s in c.segments"
                        :key="s.series"
                        :d="s.d"
                        :class="FILLS[s.series]"
                    />
                </g>
            </svg>
            <div
                v-if="active !== null"
                class="pointer-events-none absolute top-0 z-10 rounded-md border bg-popover px-2 py-1 text-xs text-popover-foreground shadow"
                :style="{
                    insetInlineStart: `${Math.min(85, Math.max(15, ((PAD.start + (active + 0.5) * slot) / W) * 100))}%`,
                    transform: 'translateX(-50%)',
                }"
                data-test="chart-tooltip"
            >
                <p class="font-medium">
                    {{ label(chart.labels[active] ?? '') }}
                </p>
                <p
                    v-for="(s, n) in chart.series"
                    :key="s.label"
                    class="flex items-center gap-1"
                >
                    <span class="size-2 rounded-sm" :class="SWATCHES[n]" />{{
                        $t(s.label)
                    }}
                    <bdi class="ms-auto ps-2 tabular-nums">{{
                        value(s.values[active] ?? 0)
                    }}</bdi>
                </p>
                <p v-if="chart.series.length > 1" class="border-t pt-0.5">
                    {{ $t('core:dashboard.chart_total') }}
                    <bdi class="tabular-nums">{{
                        value(totals[active] ?? 0)
                    }}</bdi>
                </p>
            </div>
        </div>
        <ul
            v-if="chart.notes?.length"
            class="mt-2 space-y-1 text-sm text-muted-foreground"
            data-test="chart-notes"
        >
            <li v-for="note in chart.notes" :key="note">{{ $t(note) }}</li>
        </ul>
    </section>
</template>
