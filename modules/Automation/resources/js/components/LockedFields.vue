<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { t } from '@/i18n/strings';
import { showAmount } from '@/lib/decimal';
import { counting } from '../types';
import type { Action, Setting, Step, Trigger, Values } from '../types';
import StepList from './StepList.vue';

/** What a step says that this person may not use: to read, never to change. */
defineProps<{
    settings: Setting[];
    values: Values;
    path: string;
    errors: Record<string, string | undefined>;
    trigger: Trigger;
    actions: Action[];
}>();

/** A choice is only an id here: its name is for who may choose it. */
function shown(s: Setting, value: unknown): string {
    if (s.kind === 'choice' || s.kind === 'choices') {
        return (Array.isArray(value) ? value.length > 0 : value)
            ? t('automation:locked_choice')
            : t('automation:not_set');
    }

    const text = String(value ?? '');

    return s.kind === 'amount'
        ? showAmount(text)
        : text || t('automation:not_set');
}
</script>

<template>
    <div class="space-y-3 text-sm sm:col-span-2" data-test="locked-step">
        <p class="text-muted-foreground">{{ $t('automation:locked_hint') }}</p>
        <dl class="space-y-2">
            <template v-for="s in counting(settings, values)" :key="s.key">
                <div v-if="s.kind === 'list'" class="space-y-2">
                    <dt class="font-medium">{{ s.name ?? $t(s.label) }}</dt>
                    <dd
                        v-for="(entry, i) in (values[s.key] ?? []) as Values[]"
                        :key="i"
                        class="border-s-2 ps-4"
                    >
                        <dl class="space-y-2">
                            <div
                                v-for="e in counting(s.each ?? [], entry)"
                                :key="e.key"
                            >
                                <dt class="text-muted-foreground">
                                    {{ e.name ?? $t(e.label) }}
                                </dt>
                                <dd dir="auto" class="break-words">
                                    {{ shown(e, entry[e.key]) }}
                                </dd>
                            </div>
                        </dl>
                    </dd>
                </div>
                <div v-else-if="s.kind === 'steps'" class="space-y-2">
                    <dt class="font-medium">{{ s.name ?? $t(s.label) }}</dt>
                    <dd class="border-s-2 ps-4">
                        <StepList
                            :model-value="(values[s.key] ?? []) as Step[]"
                            :path="`${path}.${s.key}`"
                            :errors="errors"
                            :trigger="trigger"
                            :actions="actions"
                            disabled
                        />
                    </dd>
                </div>
                <div v-else>
                    <dt class="text-muted-foreground">
                        {{ s.name ?? $t(s.label) }}
                    </dt>
                    <dd dir="auto" class="break-words whitespace-pre-wrap">
                        {{ shown(s, values[s.key]) }}
                    </dd>
                </div>
            </template>
        </dl>
    </div>
</template>
