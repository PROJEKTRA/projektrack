<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { ArrowDown, ArrowUp, X } from '@lucide/vue';
import { computed } from 'vue';
import InputError from '@/components/InputError.vue';
import SelectField from '@/components/SelectField.vue';
import { Button } from '@/components/ui/button';
import { t } from '@/i18n/strings';
import { blank } from '../types';
import type { Action, Step, Trigger } from '../types';
import LockedFields from './LockedFields.vue';
import SettingFields from './SettingFields.vue';

/** Steps in order; a step can hold steps of its own. */
const props = defineProps<{
    path: string;
    errors: Record<string, string | undefined>;
    trigger: Trigger;
    actions: Action[];
    disabled?: boolean;
}>();
const steps = defineModel<Step[]>({ required: true });

const possible = computed(() =>
    props.actions.filter(
        (a) =>
            !a.locked && (a.items === null || a.items === props.trigger.items),
    ),
);
const action = (step: Step) => props.actions.find((a) => a.key === step.do);
const settings = (step: Step) => action(step)?.settings ?? [];

function offered(step: Step) {
    return [
        ...(step.do === ''
            ? [{ value: '', text: t('automation:choose') }]
            : []),
        ...possible.value.map((a) => ({ value: a.key, text: t(a.label) })),
        ...(step.do !== '' && !possible.value.some((a) => a.key === step.do)
            ? [
                  {
                      value: step.do,
                      text: t(
                          (action(step)?.locked && action(step)?.label) ||
                              'automation:gone',
                      ),
                  },
              ]
            : []),
    ];
}

function choose(index: number, key: string): void {
    steps.value = steps.value.map((s, i) =>
        i === index
            ? {
                  do: key,
                  settings: blank(
                      props.actions.find((a) => a.key === key)?.settings ?? [],
                  ),
              }
            : s,
    );
}

function shift(index: number, by: number): void {
    const list = [...steps.value];
    const [step] = list.splice(index, 1);

    if (step) {
        list.splice(index + by, 0, step);
        steps.value = list;
    }
}
</script>

<template>
    <div class="space-y-3">
        <ol class="space-y-3">
            <li
                v-for="(step, i) in steps"
                :id="`${path}.${i}`"
                :key="i"
                class="grid gap-4 rounded-lg border p-4 sm:grid-cols-2"
                data-test="step"
            >
                <SelectField
                    :model-value="step.do"
                    :name="`${path}.${i}.do`"
                    :label="$t('automation:step', { n: i + 1 })"
                    :errors="errors"
                    :options="offered(step)"
                    @update:model-value="choose(i, $event)"
                />
                <div v-if="!disabled" class="flex items-end justify-end gap-1">
                    <Button
                        type="button"
                        size="icon"
                        variant="ghost"
                        :disabled="i === 0"
                        :aria-label="$t('automation:up', { n: i + 1 })"
                        @click="shift(i, -1)"
                        ><ArrowUp class="size-4" aria-hidden="true"
                    /></Button>
                    <Button
                        type="button"
                        size="icon"
                        variant="ghost"
                        :disabled="i === steps.length - 1"
                        :aria-label="$t('automation:down', { n: i + 1 })"
                        @click="shift(i, 1)"
                        ><ArrowDown class="size-4" aria-hidden="true"
                    /></Button>
                    <Button
                        type="button"
                        size="icon"
                        variant="ghost"
                        :aria-label="$t('automation:remove', { n: i + 1 })"
                        @click="steps = steps.filter((_, x) => x !== i)"
                        ><X class="size-4" aria-hidden="true"
                    /></Button>
                </div>
                <LockedFields
                    v-if="action(step)?.locked"
                    :settings="settings(step)"
                    :values="step.settings"
                    :path="`${path}.${i}.settings`"
                    :errors="errors"
                    :trigger="trigger"
                    :actions="actions"
                />
                <SettingFields
                    v-else
                    v-model="step.settings"
                    :settings="settings(step)"
                    :path="`${path}.${i}.settings`"
                    :errors="errors"
                    :trigger="trigger"
                    :actions="actions"
                    :disabled="disabled"
                />
            </li>
        </ol>
        <InputError :message="errors[path]" />
        <Button
            v-if="!disabled"
            type="button"
            size="sm"
            variant="outline"
            data-test="add-step"
            @click="steps = [...steps, { do: '', settings: {} }]"
            >{{ $t('automation:add_step') }}</Button
        >
    </div>
</template>
