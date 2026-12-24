<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { Check } from '@lucide/vue';
import { computed, ref } from 'vue';
import GettingStartedController from '@/actions/App/Http/Controllers/GettingStartedController';
import Heading from '@/components/Heading.vue';
import { Button } from '@/components/ui/button';
import type { Step } from '@/lib/steps';

/*
 * S-1713: the first setup one step at a time. Each step is its own page; the list says what is done,
 * what was skipped and what is left, so it can be left and resumed at any time.
 */
const props = defineProps<{ steps: Step[]; current: number }>();

const at = ref(props.current);
const step = computed(() => props.steps[at.value]);
const done = computed(() => props.steps.filter((s) => s.done).length);

function skip(label: string): void {
    router.post(
        GettingStartedController.skip.url(),
        { step: label },
        {
            preserveScroll: true,
            onSuccess: () =>
                (at.value = Math.min(at.value + 1, props.steps.length - 1)),
        },
    );
}
</script>

<template>
    <Head :title="$t('core:setup.title')" />

    <div class="max-w-2xl space-y-6 px-4 py-6">
        <Heading
            :title="$t('core:setup.title')"
            :description="
                $t('core:setup.progress', { done, total: steps.length })
            "
        />

        <ol class="space-y-1">
            <li v-for="(s, i) in steps" :key="s.label">
                <button
                    type="button"
                    class="flex w-full items-center gap-3 rounded-lg px-3 py-2 text-start text-sm ring-ring outline-hidden focus-visible:ring-2"
                    :class="i === at ? 'bg-accent font-medium' : ''"
                    :aria-current="i === at ? 'step' : undefined"
                    :data-test="`setup-step-${i}`"
                    @click="at = i"
                >
                    <span
                        class="grid size-6 shrink-0 place-items-center rounded-full border text-xs"
                        aria-hidden="true"
                        ><Check v-if="s.done" class="size-4" /><template
                            v-else
                            >{{ i + 1 }}</template
                        ></span
                    >
                    <span class="grow">{{ $t(s.label) }}</span>
                    <span v-if="s.done" class="text-muted-foreground">{{
                        $t('core:setup.done')
                    }}</span>
                    <span v-else-if="s.skipped" class="text-muted-foreground">{{
                        $t('core:setup.skipped')
                    }}</span>
                </button>
            </li>
        </ol>

        <div v-if="step" class="flex flex-wrap gap-2" data-test="setup-actions">
            <Button as-child>
                <Link :href="step.href" data-test="setup-open">{{
                    $t('core:setup.open')
                }}</Link>
            </Button>
            <Button
                v-if="!step.done && !step.skipped"
                variant="secondary"
                data-test="setup-skip"
                @click="skip(step.label)"
                >{{ $t('core:setup.skip') }}</Button
            >
            <Button variant="ghost" :disabled="at === 0" @click="at--">{{
                $t('core:setup.back')
            }}</Button>
            <Button
                variant="ghost"
                :disabled="at >= steps.length - 1"
                data-test="setup-next"
                @click="at++"
                >{{ $t('core:setup.next') }}</Button
            >
        </div>
    </div>
</template>
