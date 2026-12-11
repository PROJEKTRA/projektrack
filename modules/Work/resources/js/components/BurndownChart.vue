<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { computed, ref } from 'vue';
import { formatDay, formatNumber } from '@/i18n/formats';

/** What is left day by day, beside an even way down to zero. */
const props = defineProps<{
    days: { day: string; left: number | null; ideal: number }[];
}>();

const W = 640;
const H = 240;
const PAD = { top: 12, bottom: 28, start: 44, end: 40 };
const table = ref(false);

const top = computed(() => {
    const most = Math.max(
        1,
        ...props.days.map((d) => Math.max(d.left ?? 0, d.ideal)),
    );
    const step = [1, 2, 5, 10, 20, 50, 100, 200, 500, 1000, 2000, 5000].find(
        (s) => s * 4 >= most,
    );

    return (step ?? Math.ceil(most / 4)) * 4;
});
const x = (i: number) =>
    PAD.start +
    (i / Math.max(1, props.days.length - 1)) * (W - PAD.start - PAD.end);
const y = (v: number) =>
    PAD.top + (1 - v / top.value) * (H - PAD.top - PAD.bottom);
const line = (of: (d: (typeof props.days)[number]) => number | null) =>
    props.days
        .flatMap((d, i) => {
            const v = of(d);

            return v === null ? [] : [`${x(i)},${y(v)}`];
        })
        .join(' ');
const every = computed(() => Math.max(1, Math.ceil(props.days.length / 7)));
const show = (v: number) => formatNumber(v, Number.isInteger(v) ? 0 : 1);
</script>

<template>
    <div>
        <div class="flex flex-wrap items-center gap-4 text-sm">
            <span class="inline-flex items-center gap-1.5 text-muted-foreground"
                ><span
                    class="h-0.5 w-4 bg-[#257de0] dark:bg-[#338ced]"
                    aria-hidden="true"
                />{{ $t('work:report.left') }}</span
            >
            <span class="inline-flex items-center gap-1.5 text-muted-foreground"
                ><span
                    class="w-4 border-t-2 border-dashed border-muted-foreground"
                    aria-hidden="true"
                />{{ $t('work:report.ideal') }}</span
            >
            <button
                type="button"
                class="text-muted-foreground underline"
                :aria-pressed="table"
                @click="table = !table"
            >
                {{
                    table
                        ? $t('core:dashboard.chart_show')
                        : $t('core:dashboard.chart_table')
                }}
            </button>
        </div>
        <table v-if="table" class="mt-3 w-full text-sm">
            <thead>
                <tr class="text-muted-foreground">
                    <th scope="col" class="py-1 text-start font-medium">
                        {{ $t('work:report.day') }}
                    </th>
                    <th scope="col" class="py-1 text-end font-medium">
                        {{ $t('work:report.left') }}
                    </th>
                    <th scope="col" class="py-1 text-end font-medium">
                        {{ $t('work:report.ideal') }}
                    </th>
                </tr>
            </thead>
            <tbody>
                <tr v-for="d in days" :key="d.day" class="border-t">
                    <th scope="row" class="py-1 text-start font-normal">
                        <bdi>{{ formatDay(d.day) }}</bdi>
                    </th>
                    <td class="py-1 text-end tabular-nums">
                        {{ d.left === null ? '' : show(d.left) }}
                    </td>
                    <td class="py-1 text-end tabular-nums">
                        {{ formatNumber(d.ideal, 1) }}
                    </td>
                </tr>
            </tbody>
        </table>
        <svg
            v-else
            :viewBox="`0 0 ${W} ${H}`"
            class="mt-3 w-full max-w-3xl"
            role="img"
            dir="ltr"
            :aria-label="$t('work:report.burndown')"
            data-test="burndown"
        >
            <g v-for="n in 5" :key="n">
                <line
                    :x1="PAD.start"
                    :x2="W - PAD.end"
                    :y1="y(((n - 1) * top) / 4)"
                    :y2="y(((n - 1) * top) / 4)"
                    class="stroke-border"
                />
                <text
                    :x="PAD.start - 8"
                    :y="y(((n - 1) * top) / 4) + 4"
                    text-anchor="end"
                    class="fill-muted-foreground text-[11px]"
                >
                    {{ show(((n - 1) * top) / 4) }}
                </text>
            </g>
            <template v-for="(d, i) in days" :key="d.day">
                <text
                    v-if="i % every === 0"
                    :x="x(i)"
                    :y="H - 8"
                    text-anchor="middle"
                    class="fill-muted-foreground text-[11px]"
                >
                    {{ formatDay(d.day) }}
                </text>
            </template>
            <polyline
                :points="line((d) => d.ideal)"
                fill="none"
                stroke-width="2"
                stroke-dasharray="5 4"
                class="stroke-muted-foreground"
            />
            <polyline
                :points="line((d) => d.left)"
                fill="none"
                stroke-width="2"
                stroke-linejoin="round"
                class="stroke-[#257de0] dark:stroke-[#338ced]"
            />
            <template v-for="(d, i) in days" :key="d.day">
                <circle
                    v-if="d.left !== null"
                    :cx="x(i)"
                    :cy="y(d.left)"
                    r="4"
                    class="fill-[#257de0] dark:fill-[#338ced]"
                >
                    <title>{{ formatDay(d.day) }}: {{ show(d.left) }}</title>
                </circle>
            </template>
        </svg>
    </div>
</template>
