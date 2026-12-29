<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { Check } from '@lucide/vue';
import { computed, ref } from 'vue';
import GettingStartedController from '@/actions/App/Http/Controllers/GettingStartedController';
import SampleController from '@/actions/App/Http/Controllers/SampleController';
import Heading from '@/components/Heading.vue';
import { Button } from '@/components/ui/button';
import { t } from '@/i18n/strings';
import { assistantOpen } from '@/lib/assistant';
import type { Step } from '@/lib/steps';

/*
 * S-1713: the first setup one step at a time. Each step is its own page; the list says what is done,
 * what was skipped and what is left, so it can be left and resumed at any time.
 */
const props = defineProps<{
    steps: Step[];
    current: number;
    /** Sample data (S-1798): whether it is offered, and what of it is there. */
    samples: { offered: boolean; names: string[] };
    /** The assistant can read the company data from a document (S-1865). */
    papers: boolean;
}>();

const at = ref(props.current);
const step = computed(() => props.steps[at.value]);
const done = computed(() => props.steps.filter((s) => s.done).length);

const page = usePage();
/** What kept the samples from being removed. */
const inUse = computed(
    () =>
        (
            page.flash as {
                samplesInUse?: {
                    renamed: string[];
                    areas: Record<string, number>;
                };
            }
        ).samplesInUse,
);
const working = ref(false);
const options = {
    preserveScroll: true,
    onStart: () => (working.value = true),
    onFinish: () => (working.value = false),
};

function makeSamples(): void {
    router.post(SampleController.store.url(), {}, options);
}

function removeSamples(): void {
    if (window.confirm(t('core:samples.confirm'))) {
        router.delete(SampleController.destroy.url(), options);
    }
}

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

        <section
            v-if="papers"
            class="space-y-3 rounded-lg border p-4 text-sm"
            data-test="setup-papers"
        >
            <p class="text-muted-foreground">
                {{ $t('core:setup.papers_hint') }}
            </p>
            <Button
                variant="secondary"
                data-test="setup-papers-open"
                @click="assistantOpen = true"
                >{{ $t('core:setup.papers') }}</Button
            >
        </section>

        <section
            v-if="samples.offered || samples.names.length > 0"
            class="space-y-3 rounded-lg border p-4 text-sm"
            data-test="samples"
        >
            <h2 class="font-medium">{{ $t('core:samples.title') }}</h2>
            <template v-if="samples.offered">
                <p class="text-muted-foreground">
                    {{ $t('core:samples.help') }}
                </p>
                <Button
                    variant="secondary"
                    :disabled="working"
                    data-test="make-samples"
                    @click="makeSamples"
                    >{{ $t('core:samples.make') }}</Button
                >
            </template>
            <template v-else>
                <p class="text-muted-foreground">
                    {{ $t('core:samples.present') }}
                </p>
                <ul class="list-disc ps-5">
                    <li v-for="(name, i) in samples.names" :key="i" dir="auto">
                        {{ name }}
                    </li>
                </ul>
                <div
                    v-if="inUse"
                    role="alert"
                    class="space-y-2 rounded-input border border-warning px-3 py-2"
                    data-test="samples-in-use"
                >
                    <p>{{ $t('core:samples.in_use') }}</p>
                    <ul class="list-disc ps-5">
                        <li v-for="(count, area) in inUse.areas" :key="area">
                            {{ $t(`core:data_reset.area.${area}`) }}:
                            {{ count }}
                        </li>
                        <li v-for="(name, i) in inUse.renamed" :key="i">
                            {{ $t('core:samples.renamed', { name }) }}
                        </li>
                    </ul>
                </div>
                <Button
                    variant="secondary"
                    :disabled="working"
                    data-test="remove-samples"
                    @click="removeSamples"
                    >{{ $t('core:samples.remove') }}</Button
                >
            </template>
        </section>
    </div>
</template>
