<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { Link, usePage } from '@inertiajs/vue3';
import { useEventListener } from '@vueuse/core';
import { computed, nextTick, ref, useId, watch } from 'vue';
import { Button } from '@/components/ui/button';
import { currentStep } from '@/lib/tour';
import {
    closeWelcome,
    offerWelcome,
    welcome,
    welcomeSteps,
} from '@/lib/welcome';

/**
 * The short product tour (S-1714): a small card in a corner. Not a modal: the
 * page stays usable and the focus is not taken or held.
 */
const page = usePage();
const card = ref<HTMLElement | null>(null);
const titleId = useId();

const steps = computed(() =>
    welcomeSteps(
        page.props.auth.permissions ?? [],
        page.props.auth.permissionsAnywhere ?? [],
    ),
);
const shown = computed(
    () =>
        welcome.value !== null &&
        welcome.value.user === page.props.auth.user?.id &&
        !currentStep.value,
);
const at = computed(() =>
    Math.min(welcome.value?.at ?? 0, steps.value.length - 1),
);
const step = computed(() => steps.value[at.value]!);

// Not by itself over the set-up of the second factor or a password step.
watch(
    () => page.component,
    (name) => {
        const user = page.props.auth.user;

        if (user && !/^(auth\/|shared\/|settings\/Security$)/.test(name)) {
            offerWelcome(user);
        }
    },
    { immediate: true },
);

const focused = () => !!card.value?.contains(document.activeElement);

async function go(by: number): Promise<void> {
    const had = focused();
    welcome.value!.at = at.value + by;
    await nextTick();

    // The button that was pressed may be gone on this step.
    if (had && !focused()) {
        card.value?.focus({ preventScroll: true });
    }
}

function close(): void {
    const had = focused();
    closeWelcome();

    if (had) {
        document.querySelector<HTMLElement>('[data-test="help"]')?.focus();
    }
}

useEventListener(window, 'keydown', (event: KeyboardEvent) => {
    if (event.key !== 'Escape' || event.defaultPrevented || !shown.value) {
        return;
    }

    const target = event.target instanceof Element ? event.target : null;

    // Escape in a field or with an open menu or dialog belongs to that.
    if (
        !card.value?.contains(target) &&
        (target?.closest('input, textarea, select, [contenteditable="true"]') ||
            document.querySelector(
                '[role="dialog"]:not([data-test="product-tour"]), [role="menu"], [role="listbox"]',
            ))
    ) {
        return;
    }

    close();
});
</script>

<template>
    <div
        v-if="shown"
        ref="card"
        role="dialog"
        aria-modal="false"
        :aria-labelledby="titleId"
        tabindex="-1"
        data-test="product-tour"
        class="fixed end-4 bottom-4 z-40 flex max-h-[calc(100dvh-2rem)] w-88 max-w-[calc(100vw-2rem)] animate-in flex-col gap-3 overflow-y-auto rounded-xl border bg-popover p-4 text-sm text-popover-foreground shadow-lg outline-hidden fade-in slide-in-from-bottom-4 focus-visible:ring-2 focus-visible:ring-ring motion-reduce:animate-none print:hidden"
    >
        <p class="text-xs text-muted-foreground">
            {{ $t('core:tour.welcome.title') }}
            <bdi class="ms-1">{{
                $t('core:tour.progress', { step: at + 1, all: steps.length })
            }}</bdi>
        </p>
        <div class="flex gap-1" aria-hidden="true">
            <span
                v-for="(s, i) in steps"
                :key="s.title"
                class="h-1 flex-1 rounded-full transition-colors"
                :class="i <= at ? 'bg-primary' : 'bg-muted'"
            />
        </div>
        <div class="space-y-1" aria-live="polite">
            <h2 :id="titleId" class="text-base font-semibold">
                {{ $t(step.title) }}
            </h2>
            <p>{{ $t(step.text) }}</p>
        </div>
        <Link
            v-if="step.href"
            :href="step.href"
            class="inline-flex min-h-10 items-center self-start font-medium text-link underline underline-offset-4"
            data-test="product-tour-link"
            >{{ $t('core:tour.welcome.open') }}</Link
        >
        <div class="flex flex-wrap items-center justify-between gap-2">
            <Button
                variant="ghost"
                class="h-10"
                data-test="product-tour-skip"
                @click="close"
                >{{ $t('core:tour.welcome.skip') }}</Button
            >
            <div class="ms-auto flex gap-2">
                <Button
                    v-if="at > 0"
                    variant="secondary"
                    class="h-10"
                    data-test="product-tour-back"
                    @click="go(-1)"
                    >{{ $t('core:tour.back') }}</Button
                >
                <Button
                    class="h-10"
                    data-test="product-tour-next"
                    @click="at + 1 < steps.length ? go(1) : close()"
                    >{{
                        at + 1 < steps.length
                            ? $t('core:tour.next')
                            : $t('core:tour.done')
                    }}</Button
                >
            </div>
        </div>
    </div>
</template>
