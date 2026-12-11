<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { router, usePage } from '@inertiajs/vue3';
import {
    computed,
    nextTick,
    onBeforeUnmount,
    onMounted,
    ref,
    watch,
} from 'vue';
import { Button } from '@/components/ui/button';
import { currentStep, endTour, goTour, progress } from '@/lib/tour';

/** The current step of a guided tour (PRD-HELP-02), beside the element it is about. */
const GAP = 12;
const box = ref<DOMRect | null>(null);
const card = ref<HTMLElement | null>(null);
const size = ref({ width: 320, height: 180 });
const back = ref(false);
let tries = 0;
let timer = 0;

const target = (): Element | null =>
    currentStep.value && usePage().component === currentStep.value.page
        ? ([...document.querySelectorAll(currentStep.value.target)].find(
              (e) => e.getClientRects().length > 0,
          ) ?? null)
        : null;

function measure(): void {
    box.value = target()?.getBoundingClientRect() ?? null;
}

function go(by: number): void {
    back.value = by < 0;
    goTour(by);
}

/** Wait for the page, then leave a step out whose element this person does not have. */
function look(): void {
    window.clearTimeout(timer);

    if (!currentStep.value) {
        box.value = null;

        return;
    }

    const element = target();

    if (element) {
        element.scrollIntoView({ block: 'center' });
        measure();
        void nextTick(() => {
            size.value = {
                width: card.value?.offsetWidth ?? 320,
                height: card.value?.offsetHeight ?? 180,
            };
            card.value?.focus({ preventScroll: true });
        });

        return;
    }

    box.value = null;

    if (++tries > 20) {
        tries = 0;
        goTour(back.value ? -1 : 1);

        return;
    }

    timer = window.setTimeout(look, 150);
}

watch(currentStep, () => {
    tries = 0;
    look();
});

const place = computed(() => {
    const b = box.value;

    if (!b) {
        return null;
    }

    const below = b.bottom + GAP + size.value.height < window.innerHeight;
    const y = below
        ? b.bottom + GAP
        : Math.max(GAP, b.top - GAP - size.value.height);
    const x = Math.min(
        Math.max(GAP, b.x),
        window.innerWidth - size.value.width - GAP,
    );

    return {
        ring: {
            transform: `translate(${b.x - 4}px, ${b.y - 4}px)`,
            width: `${b.width + 8}px`,
            height: `${b.height + 8}px`,
        },
        card: { transform: `translate(${x}px, ${y}px)` },
    };
});

const stop = router.on('navigate', () => {
    if (currentStep.value && location.pathname !== currentStep.value.href) {
        endTour();
    }
});

onMounted(() => {
    window.addEventListener('resize', measure);
    window.addEventListener('scroll', measure, true);
    look();
});
onBeforeUnmount(() => {
    window.clearTimeout(timer);
    window.removeEventListener('resize', measure);
    window.removeEventListener('scroll', measure, true);
    stop();
});
</script>

<template>
    <!-- Coordinates of the window, also in languages from right to left. -->
    <div
        v-if="currentStep && place"
        dir="ltr"
        class="pointer-events-none fixed inset-0 z-50"
    >
        <div
            class="absolute rounded-md ring-4 ring-primary"
            :style="place.ring"
            aria-hidden="true"
        />
        <div
            ref="card"
            role="dialog"
            tabindex="-1"
            :dir="$page.props.strings?.dir ?? 'ltr'"
            :aria-label="$t(progress.title)"
            class="pointer-events-auto absolute w-80 max-w-[calc(100vw-1.5rem)] space-y-3 rounded-lg border bg-popover p-4 text-sm text-popover-foreground shadow-lg outline-hidden"
            :style="place.card"
            data-test="tour-step"
            @keydown.esc="endTour"
        >
            <p class="text-xs text-muted-foreground">
                {{ $t(progress.title) }}
                <bdi class="ms-1">{{
                    $t('core:tour.progress', {
                        step: progress.step,
                        all: progress.all,
                    })
                }}</bdi>
            </p>
            <p aria-live="polite">{{ $t(currentStep.text) }}</p>
            <div class="flex flex-wrap justify-between gap-2">
                <Button size="sm" variant="ghost" @click="endTour">{{
                    $t('core:tour.end')
                }}</Button>
                <div class="flex gap-2">
                    <Button
                        v-if="progress.step > 1"
                        size="sm"
                        variant="secondary"
                        @click="go(-1)"
                        >{{ $t('core:tour.back') }}</Button
                    >
                    <Button size="sm" data-test="tour-next" @click="go(1)">{{
                        progress.step < progress.all
                            ? $t('core:tour.next')
                            : $t('core:tour.done')
                    }}</Button>
                </div>
            </div>
        </div>
    </div>
</template>
