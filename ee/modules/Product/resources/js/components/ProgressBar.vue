<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    Proprietary. Not part of the Community Edition.
-->
<script setup lang="ts">
import { computed } from 'vue';
import { t } from '@/i18n/strings';
import { formatDecimal } from '@/lib/decimal';
import { formatHours } from '@/lib/hours';
import type { Progress } from '../types';

/** Work done of all work: the words say it, the bar only shows it. */
const props = defineProps<{ progress: Progress }>();

const amount = (value: string) =>
    props.progress.unit === 'minutes'
        ? formatHours(Number(value))
        : formatDecimal(value);
/** Tasks, and none of them has an estimate: 0 of 0 would say nothing. */
const bare = computed(
    () =>
        props.progress.count > 0 &&
        props.progress.missing === props.progress.count,
);
const text = computed(() =>
    props.progress.count === 0
        ? t('product:progress.none')
        : bare.value
          ? t('product:progress.bare', { n: props.progress.count })
          : t(`product:progress.${props.progress.unit}`, {
                done: amount(props.progress.done),
                all: amount(props.progress.all),
            }),
);
</script>

<template>
    <div class="space-y-1 text-sm">
        <div class="flex items-baseline justify-between gap-3">
            <span class="text-muted-foreground">{{ text }}</span>
            <bdi v-if="progress.percent !== null" class="font-medium"
                >{{ formatDecimal(String(progress.percent)) }} %</bdi
            >
        </div>
        <div
            v-if="progress.percent !== null"
            class="h-2 overflow-hidden rounded-full bg-muted"
            aria-hidden="true"
        >
            <div
                class="h-full rounded-full bg-chart-1"
                :style="{ inlineSize: `${progress.percent}%` }"
            ></div>
        </div>
        <p v-if="progress.missing && !bare" class="text-muted-foreground">
            <slot name="missing">{{
                $t('product:progress.from', {
                    with: progress.count - progress.missing,
                    count: progress.count,
                })
            }}</slot>
        </p>
        <p v-if="progress.beyond" class="text-xs text-muted-foreground">
            {{ $t('product:progress.beyond') }}
        </p>
    </div>
</template>
