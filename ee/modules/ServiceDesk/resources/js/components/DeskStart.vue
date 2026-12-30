<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    Proprietary. Not part of the Community Edition.
-->
<script setup lang="ts">
import { Link, router } from '@inertiajs/vue3';
import { Check } from '@lucide/vue';
import { computed, ref } from 'vue';
import StartController from '@/actions/Modules/ServiceDesk/Http/StartController';
import { Button } from '@/components/ui/button';
import { t } from '@/i18n/strings';
import type { Start } from '../types';

/** The first steps of a service desk, and its sample (S-1988). */
const props = defineProps<{ start: Start }>();

const working = ref(false);
const options = {
    preserveScroll: true,
    onStart: () => {
        working.value = true;
    },
    onFinish: () => {
        working.value = false;
    },
};
const settled = computed(
    () => props.start.steps.filter((s) => s.done || s.skipped).length,
);

const skip = (step: string, skipped: boolean) =>
    router.put(StartController.skip.url(step), { skipped }, options);
const add = () => router.post(StartController.add.url(), {}, options);

function remove(): void {
    if (window.confirm(t('servicedesk:start.sample_confirm'))) {
        router.delete(StartController.remove.url(), options);
    }
}
</script>

<template>
    <section
        class="space-y-4 rounded-card border bg-card p-5"
        aria-labelledby="desk-start"
        data-test="desk-start"
    >
        <template v-if="start.steps.length > 0">
            <div class="flex flex-wrap items-baseline gap-x-3 gap-y-1">
                <h2 id="desk-start" class="font-medium">
                    {{ $t('servicedesk:start.title') }}
                </h2>
                <span class="text-sm text-muted-foreground">{{
                    $t('core:dashboard.steps_done', {
                        done: settled,
                        all: start.steps.length,
                    })
                }}</span>
            </div>
            <ol class="grid gap-3 lg:grid-cols-2">
                <li
                    v-for="(s, i) in start.steps"
                    :key="s.key"
                    class="flex items-start gap-3 text-sm"
                    :data-test="`start-${s.key}`"
                >
                    <span
                        class="mt-0.5 flex size-6 shrink-0 items-center justify-center rounded-full border text-xs"
                        aria-hidden="true"
                        ><Check v-if="s.done" class="size-4" /><template
                            v-else
                            >{{ i + 1 }}</template
                        ></span
                    >
                    <span class="min-w-0 flex-1 space-y-1">
                        <Link
                            :href="s.href"
                            class="font-medium text-link underline-offset-4 hover:underline"
                            >{{ $t(`servicedesk:start.${s.key}`) }}</Link
                        >
                        <span v-if="s.done" class="text-muted-foreground">
                            · {{ $t('core:setup.done') }}</span
                        >
                        <span
                            v-else-if="s.skipped"
                            class="text-muted-foreground"
                        >
                            · {{ $t('core:setup.skipped') }}</span
                        >
                        <span class="block text-muted-foreground">{{
                            $t(`servicedesk:start.${s.key}_hint`)
                        }}</span>
                    </span>
                    <Button
                        v-if="!s.done"
                        size="sm"
                        variant="ghost"
                        :disabled="working"
                        :aria-label="`${$t(s.skipped ? 'servicedesk:start.open' : 'core:setup.skip')}: ${$t(`servicedesk:start.${s.key}`)}`"
                        data-test="start-skip"
                        @click="skip(s.key, !s.skipped)"
                        >{{
                            $t(
                                s.skipped
                                    ? 'servicedesk:start.open'
                                    : 'core:setup.skip',
                            )
                        }}</Button
                    >
                </li>
            </ol>
        </template>
        <div
            v-if="start.sample !== 'no'"
            class="flex flex-wrap items-center gap-3 text-sm"
            :class="start.steps.length > 0 ? 'border-t pt-4' : ''"
        >
            <p class="min-w-60 flex-1 text-muted-foreground">
                {{
                    $t(
                        start.sample === 'there'
                            ? 'servicedesk:start.sample_is_there'
                            : 'servicedesk:start.sample_hint',
                    )
                }}
            </p>
            <Button
                v-if="start.sample === 'there'"
                size="sm"
                variant="outline"
                :disabled="working"
                data-test="remove-sample"
                @click="remove"
                >{{ $t('servicedesk:start.sample_remove') }}</Button
            >
            <Button
                v-else
                size="sm"
                variant="outline"
                :disabled="working"
                data-test="add-sample"
                @click="add"
                >{{ $t('servicedesk:start.sample_add') }}</Button
            >
        </div>
    </section>
</template>
