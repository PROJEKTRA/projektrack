<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    Proprietary. Not part of the Community Edition.
-->
<script setup lang="ts">
import { computed } from 'vue';
import FieldHint from '@/components/FieldHint.vue';
import { formatDay, formatMonth } from '@/i18n/formats';
import { t } from '@/i18n/strings';
import { written } from '../lib/cards';
import type { Row, ShownCard } from '../lib/cards';

/** One card of a dashboard (S-2048). Each value is written out, so nothing rests on a colour or on hovering. */
const props = defineProps<{ card: ShownCard }>();

const text = (row: Row): string =>
    row.value === null
        ? t(`controlling:cards.${row.state === 'few' ? 'few' : 'not_known'}`)
        : written(row.value, props.card.unit, row.currency);

const label = (row: Row): string =>
    props.card.form === 'chart' || props.card.by === 'month'
        ? formatMonth(row.month ?? '')
        : (row.name ?? '');

/** Of each currency its own bars: amounts of two currencies do not compare. */
const groups = computed(() => {
    const found = new Map<string, Row[]>();

    for (const row of props.card.rows) {
        const key = row.currency ?? '';
        found.set(key, [...(found.get(key) ?? []), row]);
    }

    return [...found.entries()].map(([currency, rows]) => ({
        currency,
        rows,
        largest: Math.max(1, ...rows.map((r) => Math.abs(r.value ?? 0))),
    }));
});

const missing = computed(() =>
    props.card.rows.reduce((sum, row) => sum + row.missing, 0),
);
const leftOut = computed(() =>
    Math.max(0, ...props.card.rows.map((row) => row.left_out)),
);
</script>

<template>
    <section
        class="flex h-full flex-col gap-2 rounded-card border bg-card p-4"
        :aria-label="card.of ? `${card.name}, ${card.of}` : card.name"
        :data-test="`card-${card.figure}`"
    >
        <div>
            <h2 class="flex items-center gap-1 font-medium">
                {{ card.name }}
                <FieldHint
                    :id="`card-${card.id}`"
                    :label="card.name"
                    :text="card.formula"
                />
            </h2>
            <p class="text-sm text-muted-foreground">
                <template v-if="card.of"
                    ><bdi>{{ card.of }}</bdi
                    >,
                </template>
                <template v-if="card.from && card.to"
                    ><bdi>{{ formatDay(card.from) }}</bdi
                    >&nbsp;- <bdi>{{ formatDay(card.to) }}</bdi></template
                >
                <template
                    v-else-if="
                        card.form !== 'chart' &&
                        card.by !== 'month' &&
                        card.rows[0]?.month
                    "
                    >{{ formatMonth(card.rows[0].month) }}</template
                >
                <template v-else-if="card.form !== 'chart'">{{
                    $t('controlling:cards.today')
                }}</template>
            </p>
        </div>

        <p v-if="card.too_large" class="text-sm" data-test="too-large">
            {{ $t('controlling:cards.too_large') }}
        </p>
        <p
            v-else-if="card.rows.length === 0"
            class="text-sm text-muted-foreground"
            data-test="nothing"
        >
            {{ $t('controlling:cards.nothing') }}
        </p>

        <template v-else-if="card.form === 'number'">
            <p
                v-for="row in card.rows"
                :key="row.currency ?? row.name ?? ''"
                class="text-2xl font-semibold tabular-nums"
                :class="row.value === null ? 'text-lg font-medium' : ''"
                data-test="value"
            >
                <bdi>{{ text(row) }}</bdi>
                <span
                    v-if="row.name"
                    class="block text-sm font-normal text-muted-foreground"
                    ><bdi>{{ row.name }}</bdi></span
                >
            </p>
        </template>

        <template v-else-if="card.form === 'chart'">
            <table
                v-for="group in groups"
                :key="group.currency"
                class="w-full text-sm"
            >
                <caption class="sr-only">
                    {{
                        card.name
                    }}
                    {{
                        group.currency
                    }}
                </caption>
                <tbody>
                    <tr
                        v-for="row in group.rows"
                        :key="row.month"
                        data-test="bar"
                    >
                        <th
                            scope="row"
                            class="w-24 py-0.5 pe-2 text-start font-normal whitespace-nowrap"
                        >
                            {{ label(row) }}
                        </th>
                        <td class="py-0.5" aria-hidden="true">
                            <span
                                class="block h-3 rounded-e-[4px]"
                                :class="
                                    (row.value ?? 0) < 0
                                        ? 'bg-[#f47230] dark:bg-[#e76624]'
                                        : 'bg-[#257de0] dark:bg-[#338ced]'
                                "
                                :style="{
                                    inlineSize: `${(Math.abs(row.value ?? 0) / group.largest) * 100}%`,
                                }"
                            />
                        </td>
                        <td
                            class="w-px py-0.5 ps-2 text-end whitespace-nowrap tabular-nums"
                        >
                            <bdi>{{ text(row) }}</bdi>
                        </td>
                    </tr>
                </tbody>
            </table>
        </template>

        <table v-else class="w-full text-sm">
            <thead class="sr-only">
                <tr>
                    <th scope="col">
                        {{ $t(`controlling:cards.by.${card.by}`) }}
                    </th>
                    <th scope="col">{{ card.name }}</th>
                </tr>
            </thead>
            <tbody>
                <tr
                    v-for="(row, i) in card.rows"
                    :key="i"
                    class="border-t first:border-t-0"
                    data-test="row"
                >
                    <th scope="row" class="py-1 text-start font-normal">
                        <bdi>{{ label(row) }}</bdi>
                    </th>
                    <td class="py-1 text-end whitespace-nowrap tabular-nums">
                        <bdi>{{ text(row) }}</bdi>
                    </td>
                </tr>
            </tbody>
        </table>

        <div
            v-if="card.more || missing || leftOut"
            class="mt-auto space-y-0.5 text-xs text-muted-foreground"
        >
            <p v-if="card.more" data-test="more">
                {{ $t('controlling:cards.more', { count: card.more }) }}
            </p>
            <p v-if="missing" data-test="missing">
                {{ $t('controlling:cards.missing', { count: missing }) }}
            </p>
            <p v-if="leftOut" data-test="not-in-sum">
                {{ $t('controlling:cards.left_out', { count: leftOut }) }}
            </p>
        </div>
    </section>
</template>
