<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    Proprietary. Not part of the Community Edition.
-->
<script setup lang="ts">
import { computed } from 'vue';
import { formatPlain } from '@/i18n/formats';
import { t } from '@/i18n/strings';
import { formatHours } from '@/lib/hours';
import { bar } from '../load';
import type { Cell } from '../load';

/** One week or month of a person or of all: numbers in words, and a bar that says the same (S-1925). */
const props = defineProps<{ cell: Cell }>();

const known = computed(() => props.cell.available_minutes != null);
const shown = computed(() => props.cell.available_minutes !== undefined);
const over = computed(() =>
    known.value
        ? Math.max(
              0,
              props.cell.planned_minutes - (props.cell.available_minutes ?? 0),
          )
        : 0,
);
const parts = computed(() => bar(props.cell));
const hours = (key: string, minutes: number) =>
    t(`planning:cell.${key}`, { hours: formatHours(minutes) });
</script>

<template>
    <div class="space-y-0.5">
        <span v-if="known" class="block text-muted-foreground">{{
            hours('available', cell.available_minutes ?? 0)
        }}</span>
        <span v-else-if="shown" class="block text-muted-foreground">{{
            $t('planning:cell.available_unknown')
        }}</span>
        <span class="block">{{ hours('planned', cell.planned_minutes) }}</span>
        <span
            v-if="parts"
            class="relative block h-2 w-28 overflow-hidden rounded-sm bg-muted"
            aria-hidden="true"
        >
            <span class="flex h-full">
                <span
                    class="h-full bg-[#257de0] dark:bg-[#338ced]"
                    :style="{ inlineSize: `${parts.firm}%` }"
                />
                <span
                    class="h-full bg-[#f47230] dark:bg-[#e76624]"
                    :style="{ inlineSize: `${parts.tentative}%` }"
                />
            </span>
            <span
                v-if="parts.available < 100"
                class="absolute inset-y-0 w-0.5 bg-foreground"
                :style="{ insetInlineStart: `${parts.available}%` }"
            />
        </span>
        <span v-if="over > 0" class="block font-medium" data-test="over">{{
            hours('over', over)
        }}</span>
        <span
            v-else-if="known && cell.planned_minutes > 0"
            class="block text-xs text-muted-foreground"
            >{{
                hours(
                    'free',
                    (cell.available_minutes ?? 0) - cell.planned_minutes,
                )
            }}</span
        >
        <span
            v-if="(cell.weeks_over ?? 0) > 0"
            class="block font-medium"
            data-test="weeks-over"
            >{{ $t('planning:cell.weeks_over', { n: cell.weeks_over }) }}</span
        >
        <span
            v-if="cell.percent != null && cell.planned_minutes > 0"
            class="block text-xs text-muted-foreground"
            ><bdi>{{
                $t('planning:capacity.percent', {
                    percent: formatPlain(cell.percent),
                })
            }}</bdi></span
        >
        <span
            v-if="cell.tentative_minutes > 0"
            class="block text-xs text-muted-foreground"
            >{{ hours('tentative', cell.tentative_minutes) }}</span
        >
        <span
            v-if="(cell.other_minutes ?? 0) > 0"
            class="block text-xs text-muted-foreground"
            data-test="other"
            >{{ hours('other', cell.other_minutes ?? 0) }}</span
        >
        <span
            v-if="cell.waiting"
            class="block text-xs font-medium"
            data-test="waiting"
            >{{ $t('planning:cell.waiting') }}</span
        >
    </div>
</template>
