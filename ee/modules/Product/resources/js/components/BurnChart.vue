<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    Proprietary. Not part of the Community Edition.
-->
<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { computed, onMounted, ref } from 'vue';
import BacklogController from '@/actions/Modules/Product/Http/BacklogController';
import BurnController from '@/actions/Modules/Product/Http/BurnController';
import { Button } from '@/components/ui/button';
import { Skeleton } from '@/components/ui/skeleton';
import { formatDay, formatNumber } from '@/i18n/formats';
import { formatHours } from '@/lib/hours';
import { requestJson } from '@/lib/requestJson';

/** Work in all and work done, day by day, or what is left of it; also as a table (S-1943). */
const props = defineProps<{ productId: string; releaseId: string }>();

type Burn = {
    unit: string;
    days: { day: string; all: string; done: string }[];
    end: string | null;
    why: string | null;
};

const burn = ref<Burn | null>(null);
const failed = ref(false);
const way = ref<'up' | 'down'>('up');
const table = ref(false);

onMounted(async () => {
    const answer = await requestJson<Burn>(
        'GET',
        BurnController.days.url([props.productId, props.releaseId]),
    );

    if (answer.ok) {
        burn.value = answer.data;
    } else {
        failed.value = true;
    }
});

const days = computed(() =>
    (burn.value?.days ?? []).map((d) => ({
        day: d.day,
        all: Number(d.all),
        done: Number(d.done),
        left: Number(d.all) - Number(d.done),
    })),
);
const nothing = computed(() => days.value.every((d) => d.all === 0));
const show = (v: number) =>
    burn.value?.unit === 'minutes'
        ? formatHours(v)
        : formatNumber(v, Number.isInteger(v) ? 0 : 1);

const W = 640;
const H = 220;
const PAD = { top: 12, bottom: 28, start: 52, end: 28 };
const top = computed(() => {
    const most = Math.max(1, ...days.value.map((d) => d.all));
    const step = 10 ** Math.floor(Math.log10(most / 4 || 1));

    return (
        ([1, 2, 5, 10].map((n) => n * step).find((s) => s * 4 >= most) ??
            most / 4) * 4
    );
});
const x = (i: number) =>
    PAD.start +
    (i / Math.max(1, days.value.length - 1)) * (W - PAD.start - PAD.end);
const y = (v: number) =>
    PAD.top + (1 - v / top.value) * (H - PAD.top - PAD.bottom);
const line = (key: 'all' | 'done' | 'left') =>
    days.value.map((d, i) => `${x(i)},${y(d[key])}`).join(' ');
const every = computed(() => Math.max(1, Math.ceil(days.value.length / 6)));
const LOOK = {
    all: 'stroke-muted-foreground',
    done: 'stroke-chart-1',
    left: 'stroke-chart-2',
};
const lines = computed(() =>
    way.value === 'up' ? (['all', 'done'] as const) : (['left'] as const),
);
</script>

<template>
    <section
        class="space-y-3 rounded-card border bg-card p-5"
        :aria-label="$t('product:burn.title')"
        data-test="burn"
    >
        <div class="flex flex-wrap items-center justify-between gap-3">
            <h3 class="font-medium">{{ $t('product:burn.title') }}</h3>
            <div v-if="burn && !nothing" class="flex flex-wrap gap-1">
                <Button
                    v-for="w in ['up', 'down'] as const"
                    :key="w"
                    size="sm"
                    :variant="way === w ? 'secondary' : 'ghost'"
                    :aria-pressed="way === w"
                    :data-test="`burn-${w}`"
                    @click="way = w"
                    >{{ $t(`product:burn.${w}`) }}</Button
                >
                <Button
                    size="sm"
                    :variant="table ? 'secondary' : 'ghost'"
                    :aria-pressed="table"
                    data-test="burn-table"
                    @click="table = !table"
                    >{{ $t('product:burn.table') }}</Button
                >
            </div>
        </div>

        <p v-if="failed" role="alert" class="text-sm">
            {{ $t('product:burn.failed') }}
        </p>
        <Skeleton v-else-if="!burn" class="h-40 w-full" />
        <div v-else-if="nothing" class="space-y-3 text-sm">
            <p>{{ $t('product:burn.nothing') }}</p>
            <Button size="sm" variant="secondary" as-child>
                <Link :href="BacklogController.index(productId)">{{
                    $t('product:backlog.title')
                }}</Link>
            </Button>
        </div>
        <template v-else>
            <div v-if="table" class="max-h-80 overflow-auto">
                <table class="w-full text-sm">
                    <thead>
                        <tr class="text-muted-foreground">
                            <th scope="col" class="py-1 text-start font-medium">
                                {{ $t('product:burn.day') }}
                            </th>
                            <th
                                v-for="k in ['all', 'done', 'left']"
                                :key="k"
                                scope="col"
                                class="py-1 text-end font-medium"
                            >
                                {{ $t(`product:burn.${k}`) }}
                            </th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="d in days" :key="d.day" class="border-t">
                            <th scope="row" class="py-1 text-start font-normal">
                                <bdi>{{ formatDay(d.day) }}</bdi>
                            </th>
                            <td
                                v-for="k in ['all', 'done', 'left'] as const"
                                :key="k"
                                class="py-1 text-end tabular-nums"
                            >
                                <bdi>{{ show(d[k]) }}</bdi>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <template v-else>
                <ul class="flex flex-wrap gap-4 text-sm text-muted-foreground">
                    <li
                        v-for="k in lines"
                        :key="k"
                        class="inline-flex items-center gap-1.5"
                    >
                        <svg width="18" height="6" aria-hidden="true">
                            <line
                                x1="0"
                                x2="18"
                                y1="3"
                                y2="3"
                                stroke-width="2"
                                :stroke-dasharray="
                                    k === 'all' ? '5 4' : undefined
                                "
                                :class="LOOK[k]"
                            /></svg
                        >{{ $t(`product:burn.${k}`) }}
                    </li>
                </ul>
                <svg
                    :viewBox="`0 0 ${W} ${H}`"
                    class="w-full max-w-3xl"
                    role="img"
                    dir="ltr"
                    :aria-label="$t(`product:burn.${way}`)"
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
                        v-for="k in lines"
                        :key="k"
                        :points="line(k)"
                        fill="none"
                        stroke-width="2"
                        :stroke-dasharray="k === 'all' ? '5 4' : undefined"
                        :class="LOOK[k]"
                    />
                    <circle
                        v-for="k in lines"
                        :key="`dot-${k}`"
                        :cx="x(days.length - 1)"
                        :cy="y(days[days.length - 1][k])"
                        r="3"
                        class="fill-background"
                        stroke-width="2"
                        :class="LOOK[k]"
                    />
                </svg>
            </template>
            <p class="text-sm" data-test="burn-end">
                {{
                    burn.end
                        ? $t('product:burn.end', { day: formatDay(burn.end) })
                        : $t(`product:burn.why.${burn.why}`)
                }}
            </p>
        </template>
    </section>
</template>
