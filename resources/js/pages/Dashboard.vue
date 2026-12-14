<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { CircleCheck, Circle, CircleMinus } from '@lucide/vue';
import { ref } from 'vue';
import GettingStartedController from '@/actions/App/Http/Controllers/GettingStartedController';
import DashboardChart from '@/components/DashboardChart.vue';
import { Button } from '@/components/ui/button';
import { t } from '@/i18n/strings';
import type { Chart } from '@/lib/chart';
import { settledCount } from '@/lib/steps';
import type { Step } from '@/lib/steps';
import { dashboard } from '@/routes';

defineProps<{
    cards: {
        label: string;
        name?: string;
        value: string;
        href: string;
        alert?: boolean;
    }[];
    charts: Chart[];
    steps: Step[];
}>();

// Skipping is for the whole tenant (S-0936), unlike hiding the list.
const busy = ref(false);

function setSkipped(step: Step, skipped: boolean): void {
    const action = skipped
        ? GettingStartedController.skip
        : GettingStartedController.undo;

    router.post(
        action.url(),
        { step: step.label },
        {
            preserveScroll: true,
            onStart: () => (busy.value = true),
            onFinish: () => (busy.value = false),
        },
    );
}

// Only a convenience of this browser: the list is hidden, not finished.
const KEY = 'getting-started-hidden';
const hidden = ref(false);

try {
    hidden.value = localStorage.getItem(KEY) === '1';
} catch {
    // Storage is blocked: the list just stays visible.
}

function setHidden(value: boolean): void {
    hidden.value = value;

    try {
        localStorage.setItem(KEY, value ? '1' : '0');
    } catch {
        // See above.
    }
}

defineOptions({
    layout: () => ({
        breadcrumbs: [
            {
                title: t('core:nav.dashboard'),
                href: dashboard(),
            },
        ],
    }),
});
</script>

<template>
    <Head :title="$t('core:nav.dashboard')" />

    <div class="space-y-6 px-4 py-6">
        <h1 class="sr-only">{{ $t('core:nav.dashboard') }}</h1>

        <section
            v-if="steps.length && !hidden"
            class="rounded-xl border bg-card p-4"
            data-test="steps"
        >
            <div class="flex flex-wrap items-center justify-between gap-2">
                <h2 class="font-medium">{{ $t('core:dashboard.steps') }}</h2>
                <span class="text-sm text-muted-foreground">{{
                    $t('core:dashboard.steps_done', {
                        done: settledCount(steps),
                        all: steps.length,
                    })
                }}</span>
                <Button size="sm" variant="ghost" @click="setHidden(true)">{{
                    $t('core:dashboard.hide')
                }}</Button>
            </div>
            <ol class="mt-2 space-y-1">
                <li
                    v-for="step in steps"
                    :key="step.label"
                    class="flex items-center gap-2"
                    :data-test="`step-${step.label}`"
                >
                    <Link
                        :href="step.href"
                        class="flex grow items-center gap-2 rounded-md p-1 text-sm hover:bg-accent"
                    >
                        <component
                            :is="
                                step.done
                                    ? CircleCheck
                                    : step.skipped
                                      ? CircleMinus
                                      : Circle
                            "
                            class="size-4 shrink-0"
                            :class="
                                step.done
                                    ? 'text-primary'
                                    : 'text-muted-foreground'
                            "
                        />
                        <span
                            :class="
                                step.done || step.skipped
                                    ? 'text-muted-foreground'
                                    : ''
                            "
                            >{{ $t(step.label) }}</span
                        >
                        <span
                            v-if="step.skipped && !step.done"
                            class="text-xs text-muted-foreground"
                            >{{ $t('core:dashboard.skipped') }}</span
                        >
                        <span
                            v-if="step.done || !step.skipped"
                            class="sr-only"
                            >{{
                                step.done
                                    ? $t('core:dashboard.done')
                                    : $t('core:dashboard.open')
                            }}</span
                        >
                    </Link>
                    <Button
                        v-if="!step.done"
                        size="sm"
                        variant="ghost"
                        :disabled="busy"
                        :aria-label="
                            step.skipped
                                ? $t('core:dashboard.undo_skip_step', {
                                      step: $t(step.label),
                                  })
                                : $t('core:dashboard.skip_step', {
                                      step: $t(step.label),
                                  })
                        "
                        @click="setSkipped(step, !step.skipped)"
                        >{{
                            step.skipped
                                ? $t('core:dashboard.undo_skip')
                                : $t('core:dashboard.skip')
                        }}</Button
                    >
                </li>
            </ol>
        </section>
        <Button
            v-else-if="steps.length"
            size="sm"
            variant="ghost"
            @click="setHidden(false)"
            >{{ $t('core:dashboard.show') }}</Button
        >
        <p v-if="cards.length === 0" class="text-muted-foreground">
            {{ $t('core:dashboard.empty') }}
        </p>
        <ul v-else class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
            <li v-for="card in cards" :key="card.label + (card.name ?? '')">
                <Link
                    :href="card.href"
                    class="block rounded-xl border bg-card p-4 hover:bg-accent focus-visible:ring-[3px] focus-visible:ring-ring focus-visible:outline-hidden"
                >
                    <span class="block text-sm text-muted-foreground"
                        ><bdi>{{ card.name ?? $t(card.label) }}</bdi></span
                    >
                    <bdi
                        class="mt-1 block text-2xl font-semibold tabular-nums"
                        :class="card.alert ? 'text-destructive' : ''"
                        >{{ card.value }}</bdi
                    >
                </Link>
            </li>
        </ul>
        <div v-if="charts.length" class="grid gap-4 lg:grid-cols-2">
            <DashboardChart v-for="c in charts" :key="c.key" :chart="c" />
        </div>
    </div>
</template>
