<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import { Button } from '@/components/ui/button';
import { formatMoney, formatMonth, formatsLocale } from '@/i18n/formats';
import { t } from '@/i18n/strings';
import { niceMax } from '@/lib/chart';
import type { PeriodResult } from '@/lib/chart';

const props = defineProps<{ result: PeriodResult }>();

// The two colours of the other charts; expenses are striped too, so colour is not the only cue.
const SERIES = [
    {
        key: 'income',
        label: 'core:dashboard.result_income',
        paint: 'bg-[#257de0] dark:bg-[#338ced]',
    },
    {
        key: 'expense',
        label: 'core:dashboard.result_expense',
        paint: 'bg-[#f47230] bg-[image:repeating-linear-gradient(45deg,transparent_0_3px,rgb(255_255_255/0.45)_3px_5px)] dark:bg-[#e76624]',
    },
] as const;

const months = computed(() =>
    props.result.labels.map((month, i) => {
        const income = props.result.income[i] ?? 0;
        const expense = props.result.expense[i] ?? 0;

        return { month, income, expense, result: income - expense };
    }),
);

const empty = computed(() =>
    months.value.every((m) => m.income === 0 && m.expense === 0),
);
const table = ref(false);

function value(minor: number): string {
    return formatMoney(minor, props.result.currency);
}

// One axis for both; it goes below zero only when a month is negative (cancellations).
const unit = computed(
    () =>
        10 **
        (new Intl.NumberFormat('en', {
            style: 'currency',
            currency: props.result.currency,
        }).resolvedOptions().maximumFractionDigits ?? 2),
);
const all = computed(() => [...props.result.income, ...props.result.expense]);
const above = computed(() => niceMax(Math.max(0, ...all.value), unit.value));
const below = computed(() => {
    const least = Math.min(0, ...all.value);

    return least < 0 ? niceMax(-least, unit.value) : 0;
});
const span = computed(() => above.value + below.value);
const ticks = computed(() =>
    below.value
        ? [above.value, 0, -below.value]
        : [above.value, above.value / 2, 0],
);

const level = (v: number) => `${((v + below.value) / span.value) * 100}%`;

function bar(v: number) {
    return {
        blockSize: `${(Math.abs(v) / span.value) * 100}%`,
        insetBlockEnd: level(Math.min(0, v)),
    };
}

function axis(v: number): string {
    return new Intl.NumberFormat(formatsLocale(), {
        notation: Math.abs(v) / unit.value >= 10000 ? 'compact' : 'standard',
        maximumFractionDigits: 0,
    }).format(v / unit.value);
}

function describe(m: (typeof months.value)[number]): string {
    return `${formatMonth(m.month)}: ${t('core:dashboard.result_income')} ${value(m.income)}, ${t('core:dashboard.result_expense')} ${value(m.expense)}, ${t('core:dashboard.result_result')} ${value(m.result)}`;
}
</script>

<template>
    <section class="rounded-card border bg-card p-5" data-test="result-card">
        <div class="flex flex-wrap items-start justify-between gap-2">
            <div>
                <h2 class="font-medium">
                    {{ $t('core:dashboard.result_title') }}
                </h2>
                <p class="text-sm text-muted-foreground">
                    {{
                        $t('core:dashboard.result_scope', {
                            currency: result.currency,
                        })
                    }}
                </p>
            </div>
            <Button
                v-if="!empty"
                type="button"
                variant="ghost"
                class="min-h-10"
                :aria-pressed="table"
                data-test="result-table-toggle"
                @click="table = !table"
                >{{
                    table
                        ? $t('core:dashboard.chart_show')
                        : $t('core:dashboard.chart_table')
                }}</Button
            >
        </div>
        <p
            v-if="result.converted"
            class="mt-1 text-sm text-muted-foreground"
            data-test="result-converted"
        >
            {{ $t('core:dashboard.result_converted') }}
        </p>
        <p v-if="result.partial" class="mt-1 text-sm text-muted-foreground">
            {{
                result.converted
                    ? $t('core:dashboard.result_other_rest')
                    : $t('core:dashboard.result_other')
            }}
        </p>

        <div v-if="empty" class="mt-3 space-y-3" data-test="result-empty">
            <p class="text-sm text-muted-foreground">
                {{ $t('core:dashboard.result_empty') }}
            </p>
            <div v-if="result.links.length" class="flex flex-wrap gap-2">
                <Button
                    v-for="link in result.links"
                    :key="link.href"
                    as-child
                    variant="outline"
                    class="min-h-10"
                >
                    <Link :href="link.href">{{ $t(link.label) }}</Link>
                </Button>
            </div>
        </div>

        <template v-else>
            <dl class="mt-3 flex flex-wrap gap-x-10 gap-y-2">
                <div
                    v-for="key in ['income', 'expense', 'result'] as const"
                    :key="key"
                >
                    <dt class="flex items-center gap-1.5 text-sm">
                        <span
                            v-for="s in SERIES.filter((s) => s.key === key)"
                            :key="s.key"
                            class="size-3 rounded-sm"
                            :class="s.paint"
                            aria-hidden="true"
                        />
                        <span class="text-muted-foreground">{{
                            $t(`core:dashboard.result_${key}`)
                        }}</span>
                    </dt>
                    <dd
                        class="text-2xl font-semibold tabular-nums"
                        :data-test="`result-${key}`"
                    >
                        <bdi>{{ value(result.totals[key]) }}</bdi>
                    </dd>
                </div>
            </dl>

            <table
                v-if="table"
                class="mt-4 w-full text-sm"
                data-test="result-table"
            >
                <thead>
                    <tr class="text-muted-foreground">
                        <th scope="col" class="py-1 text-start font-medium">
                            {{ $t('core:dashboard.chart_period') }}
                        </th>
                        <th
                            v-for="key in [
                                'income',
                                'expense',
                                'result',
                            ] as const"
                            :key="key"
                            scope="col"
                            class="py-1 text-end font-medium"
                        >
                            {{ $t(`core:dashboard.result_${key}`) }}
                        </th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="m in months" :key="m.month" class="border-t">
                        <th scope="row" class="py-1 text-start font-normal">
                            {{ formatMonth(m.month) }}
                        </th>
                        <td
                            v-for="key in [
                                'income',
                                'expense',
                                'result',
                            ] as const"
                            :key="key"
                            class="py-1 text-end tabular-nums"
                        >
                            <bdi>{{ value(m[key]) }}</bdi>
                        </td>
                    </tr>
                </tbody>
            </table>

            <!-- Follows the reading direction: in a right to left language time runs from the right. -->
            <div v-else class="mt-4">
                <div class="flex gap-2">
                    <div
                        class="relative h-40 w-12 shrink-0 text-[11px] text-muted-foreground"
                        aria-hidden="true"
                    >
                        <span
                            v-for="v in ticks"
                            :key="v"
                            class="absolute end-0 translate-y-1/2 leading-none"
                            :style="{ insetBlockEnd: level(v) }"
                            ><bdi>{{ axis(v) }}</bdi></span
                        >
                    </div>
                    <div class="relative h-40 min-w-0 grow">
                        <div
                            v-for="v in ticks"
                            :key="v"
                            class="absolute w-full border-t"
                            :style="{ insetBlockEnd: level(v) }"
                        />
                        <div class="relative flex h-full">
                            <div
                                v-for="m in months"
                                :key="m.month"
                                class="flex h-full min-w-0 flex-1 justify-center gap-0.5 hover:bg-muted/50"
                                role="img"
                                :aria-label="describe(m)"
                                :title="describe(m)"
                                data-test="result-month"
                            >
                                <div
                                    v-for="s in SERIES"
                                    :key="s.key"
                                    class="relative h-full w-2/5 max-w-4"
                                >
                                    <div
                                        class="absolute w-full"
                                        :class="[
                                            s.paint,
                                            m[s.key] < 0
                                                ? 'rounded-b-sm'
                                                : 'rounded-t-sm',
                                        ]"
                                        :style="bar(m[s.key])"
                                        :data-bar="s.key"
                                    />
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
                <!-- Every other month is named where twelve do not fit. -->
                <div
                    class="ms-14 mt-2 flex text-[11px] text-muted-foreground"
                    aria-hidden="true"
                >
                    <span
                        v-for="(m, i) in months"
                        :key="m.month"
                        class="flex min-w-0 flex-1 justify-center whitespace-nowrap"
                        :class="
                            (months.length - 1 - i) % 2
                                ? 'invisible xl:visible'
                                : ''
                        "
                        ><bdi>{{ formatMonth(m.month) }}</bdi></span
                    >
                </div>
            </div>
        </template>
    </section>
</template>
