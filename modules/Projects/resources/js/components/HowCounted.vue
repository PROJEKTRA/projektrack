<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { ChevronDown, CircleHelp } from '@lucide/vue';
import {
    PopoverContent,
    PopoverPortal,
    PopoverRoot,
    PopoverTrigger,
} from 'reka-ui';
import { computed, ref } from 'vue';
import { formatDay } from '@/i18n/formats';
import { amountOf, missingText } from '../explained';
import type { ExplainedFigure, Explanation } from '../explained';

/** How a figure is made (S-2045): in words, its parts with their amounts, and why it is not known. */
const props = defineProps<{ explained: Explanation; figure: string }>();

const open = ref(false);
const find = (key: string): ExplainedFigure | undefined =>
    props.explained.figures.find((f) => f.key === key);
const shown = computed(() => find(props.figure));

/** Its parts; one without parts is said by work package. */
const lines = computed(() => {
    const figure = shown.value;

    if (!figure) {
        return [];
    }

    const parts = figure.parts.length
        ? figure.parts
        : [
              {
                  key: figure.key,
                  name: figure.name,
                  sign: 1,
                  value: figure.value,
              },
          ];

    return parts.map((part) => {
        const own = find(part.key);

        return {
            ...part,
            source: own?.packages.length ? own.packages : [],
            entries: own?.entries ?? null,
        };
    });
});
/** The list of what is missing opens, and the focus goes there instead of back to the figure. */
let leaving = false;
function toMissing(): void {
    leaving = true;
    open.value = false;
}
function closed(event: Event): void {
    const list = document.getElementById('missing');

    if (leaving && list instanceof HTMLDetailsElement) {
        event.preventDefault();
        list.open = true;
        list.querySelector('summary')?.focus();
    }

    leaving = false;
}
const amount = (value: number | null): string =>
    amountOf(value, shown.value?.unit ?? 'number', props.explained.currency);
</script>

<template>
    <PopoverRoot v-if="shown" v-model:open="open">
        <PopoverTrigger
            type="button"
            :aria-label="$t('projects:explained.open', { figure: shown.name })"
            class="-my-1 inline-flex size-6 shrink-0 items-center justify-center rounded-full text-muted-foreground outline-hidden hover:text-foreground focus-visible:ring-[3px] focus-visible:ring-ring print:hidden pointer-coarse:-my-3 pointer-coarse:size-10"
            :data-test="`how-${figure}`"
        >
            <CircleHelp class="size-4" aria-hidden="true" />
        </PopoverTrigger>
        <PopoverPortal>
            <PopoverContent
                side="bottom"
                align="start"
                :side-offset="6"
                :collision-padding="8"
                :aria-label="shown.name"
                class="z-50 max-h-[min(32rem,var(--reka-popover-content-available-height))] w-[min(24rem,calc(100vw-1rem))] space-y-3 overflow-y-auto rounded-card border bg-popover p-4 text-sm text-popover-foreground shadow-md outline-hidden"
                data-test="how-box"
                @close-auto-focus="closed"
            >
                <p class="font-medium">{{ shown.name }}</p>
                <p>{{ shown.formula }}</p>
                <div v-if="lines.length" class="space-y-1">
                    <component
                        :is="line.source.length ? 'details' : 'div'"
                        v-for="line in lines"
                        :key="line.key"
                        class="group"
                        :data-test="`how-part-${line.key}`"
                    >
                        <component
                            :is="line.source.length ? 'summary' : 'div'"
                            class="flex min-h-6 items-baseline justify-between gap-3 rounded-sm outline-hidden focus-visible:ring-[3px] focus-visible:ring-ring pointer-coarse:min-h-10"
                            :class="{
                                'cursor-pointer': line.source.length,
                            }"
                        >
                            <span
                                >{{
                                    line.sign < 0
                                        ? $t('projects:explained.less', {
                                              name: line.name,
                                          })
                                        : line.name
                                }}<ChevronDown
                                    v-if="line.source.length"
                                    class="ms-1 inline size-4 transition-transform group-open:rotate-180 motion-reduce:transition-none"
                                    aria-hidden="true"
                            /></span>
                            <bdi class="shrink-0 tabular-nums">{{
                                amount(line.value)
                            }}</bdi>
                        </component>
                        <div
                            v-if="line.source.length"
                            class="space-y-1 border-s ps-3 text-muted-foreground"
                        >
                            <p
                                v-for="p in line.source"
                                :key="p.id"
                                class="flex justify-between gap-3"
                            >
                                <span dir="auto">{{ p.name }}</span>
                                <bdi class="shrink-0 tabular-nums">{{
                                    amount(p.value)
                                }}</bdi>
                            </p>
                            <Link
                                v-if="line.entries"
                                :href="line.entries"
                                class="inline-flex min-h-6 items-center text-link underline underline-offset-4 pointer-coarse:min-h-10"
                                >{{ $t('projects:explained.entries') }}</Link
                            >
                        </div>
                    </component>
                    <p
                        v-if="shown.parts.length > 1"
                        class="flex justify-between gap-3 border-t pt-1 font-medium"
                        data-test="how-result"
                    >
                        <span>{{ shown.name }}</span>
                        <bdi class="shrink-0 tabular-nums">{{
                            amount(shown.value)
                        }}</bdi>
                    </p>
                </div>
                <div v-if="shown.lacks.length" data-test="how-lacks">
                    <p class="font-medium">
                        {{ $t('projects:explained.lacks') }}
                    </p>
                    <p v-for="lack in shown.lacks" :key="lack.what">
                        {{ missingText(lack) }}
                    </p>
                    <button
                        type="button"
                        class="inline-flex min-h-6 items-center text-link underline underline-offset-4 pointer-coarse:min-h-10"
                        data-test="how-to-missing"
                        @click="toMissing"
                    >
                        {{ $t('projects:explained.to_missing') }}
                    </button>
                </div>
                <p class="text-muted-foreground">
                    {{
                        $t('projects:explained.day', {
                            day: formatDay(explained.day),
                        })
                    }}
                </p>
            </PopoverContent>
        </PopoverPortal>
    </PopoverRoot>
</template>
