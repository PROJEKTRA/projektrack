<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { X } from '@lucide/vue';
import InputError from '@/components/InputError.vue';
import SelectField from '@/components/SelectField.vue';
import TextField from '@/components/TextField.vue';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { t } from '@/i18n/strings';
import { readDecimal } from '@/lib/decimal';
import { blank, counting, withGone } from '../types';
import type { Action, Setting, Step, Trigger, Values } from '../types';
import QueryField from './QueryField.vue';
import StepList from './StepList.vue';

/** The inputs of a trigger or a step, as the module describes them. */
const props = defineProps<{
    settings: Setting[];
    /** Where they stand in the rule, as errors name it. */
    path: string;
    errors: Record<string, string | undefined>;
    trigger: Trigger;
    actions: Action[];
    disabled?: boolean;
}>();
const values = defineModel<Values>({ required: true });

const text = (key: string) => String(values.value[key] ?? '');

// An amount from before S-1944 was kept as typed; the person sees it as it is read now. One already read stays:
// the field is made anew when its step moves, and "1.500" would become 1500 in Bosnian.
for (const s of props.settings) {
    if (s.kind === 'amount' && !/^\d+(\.\d+)?$/.test(text(s.key))) {
        values.value[s.key] = readDecimal(text(s.key));
    }
}

const list = (key: string) =>
    (Array.isArray(values.value[key]) ? values.value[key] : []) as string[];
const entries = (key: string) =>
    (Array.isArray(values.value[key]) ? values.value[key] : []) as Values[];
const ticks = (s: Setting) => withGone(s.options ?? [], list(s.key));

function toggle(key: string, value: string, on: boolean): void {
    values.value[key] = on
        ? [...list(key), value]
        : list(key).filter((v) => v !== value);
}

/** The name of an amount, with the currency of the customer chosen beside it. */
function amountLabel(s: Setting): string {
    const label = s.name ?? t(s.label);
    const currency = props.settings
        .find((x) => x.key === s.currency_of)
        ?.options?.find((o) => o.value === text(s.currency_of ?? ''))?.currency;

    return currency ? `${label} (${currency})` : label;
}

function choices(s: Setting) {
    const given = text(s.key);
    const options = s.options ?? [];

    return [
        ...(s.required && given !== ''
            ? []
            : [
                  {
                      value: '',
                      text: s.none
                          ? t(s.none)
                          : s.required
                            ? t('automation:choose')
                            : t(
                                  props.path === 'on'
                                      ? 'automation:any'
                                      : 'automation:not_set',
                              ),
                  },
              ]),
        ...options,
        // Gone since the rule was saved.
        ...(given !== '' && !options.some((o) => o.value === given)
            ? [{ value: given, text: t('automation:gone') }]
            : []),
    ];
}
</script>

<template>
    <template v-for="s in counting(settings, values)" :key="s.key">
        <SelectField
            v-if="s.kind === 'choice'"
            :model-value="text(s.key)"
            :name="`${path}.${s.key}`"
            :label="s.name ?? $t(s.label)"
            :errors="errors"
            :options="choices(s)"
            @update:model-value="values[s.key] = $event"
        />
        <TextField
            v-else-if="s.kind === 'number'"
            :model-value="text(s.key)"
            type="number"
            :name="`${path}.${s.key}`"
            :label="s.name ?? $t(s.label)"
            :errors="errors"
            @update:model-value="values[s.key] = String($event ?? '')"
        />
        <TextField
            v-else-if="s.kind === 'decimal'"
            :model-value="text(s.key)"
            inputmode="decimal"
            :maxlength="20"
            :name="`${path}.${s.key}`"
            :label="s.name ?? $t(s.label)"
            :errors="errors"
            @update:model-value="values[s.key] = String($event ?? '')"
        />
        <fieldset
            v-else-if="s.kind === 'choices'"
            class="grid content-start gap-1.5 sm:col-span-2"
        >
            <legend class="mb-1.5 text-sm font-medium">
                {{ s.name ?? $t(s.label) }}
            </legend>
            <div
                class="grid max-h-44 gap-1 overflow-y-auto rounded-md border p-2 sm:grid-cols-2"
            >
                <label
                    v-for="o in ticks(s)"
                    :key="o.value"
                    class="flex items-center gap-2 text-sm"
                >
                    <input
                        type="checkbox"
                        class="size-4"
                        :checked="list(s.key).includes(o.value)"
                        @change="
                            toggle(
                                s.key,
                                o.value,
                                ($event.target as HTMLInputElement).checked,
                            )
                        "
                    />
                    <bdi>{{ o.text }}</bdi>
                </label>
            </div>
            <InputError :message="errors[`${path}.${s.key}`]" />
        </fieldset>
        <div
            v-else-if="s.kind === 'steps'"
            class="space-y-2 border-s-2 ps-4 sm:col-span-2"
        >
            <p class="text-sm font-medium">{{ s.name ?? $t(s.label) }}</p>
            <StepList
                :model-value="(values[s.key] ?? []) as Step[]"
                :path="`${path}.${s.key}`"
                :errors="errors"
                :trigger="trigger"
                :actions="actions"
                :disabled="disabled"
                @update:model-value="values[s.key] = $event"
            />
        </div>
        <fieldset
            v-else-if="s.kind === 'list'"
            class="space-y-3 border-s-2 ps-4 sm:col-span-2"
        >
            <legend class="text-sm font-medium">
                {{ s.name ?? $t(s.label) }}
            </legend>
            <div
                v-for="(entry, i) in entries(s.key)"
                :key="i"
                class="grid gap-4 rounded-md border p-3 sm:grid-cols-2"
                data-test="entry"
            >
                <div
                    class="flex items-center justify-between gap-2 sm:col-span-2"
                >
                    <p class="text-sm font-medium">
                        {{ $t('automation:entry', { n: i + 2 }) }}
                    </p>
                    <Button
                        v-if="!disabled"
                        type="button"
                        size="icon"
                        variant="ghost"
                        :aria-label="
                            $t('automation:remove_entry', { n: i + 2 })
                        "
                        @click="
                            values[s.key] = entries(s.key).filter(
                                (_, x) => x !== i,
                            )
                        "
                        ><X class="size-4" aria-hidden="true"
                    /></Button>
                </div>
                <SettingFields
                    :model-value="entry"
                    :settings="s.each ?? []"
                    :path="`${path}.${s.key}.${i}`"
                    :errors="errors"
                    :trigger="trigger"
                    :actions="actions"
                    :disabled="disabled"
                />
            </div>
            <InputError :message="errors[`${path}.${s.key}`]" />
            <Button
                v-if="!disabled && entries(s.key).length < (s.max ?? 1)"
                type="button"
                size="sm"
                variant="outline"
                data-test="add-entry"
                @click="
                    values[s.key] = [...entries(s.key), blank(s.each ?? [])]
                "
                >{{ $t('automation:add_entry') }}</Button
            >
        </fieldset>
        <QueryField
            v-else-if="s.kind === 'query'"
            class="sm:col-span-2"
            :model-value="text(s.key)"
            :items="trigger.items"
            :label="s.name ?? $t(s.label)"
            :error="errors[`${path}.${s.key}`]"
            @update:model-value="values[s.key] = $event"
        />
        <div v-else class="grid gap-1.5 sm:col-span-2">
            <TextField
                v-if="s.kind === 'amount'"
                :model-value="text(s.key)"
                inputmode="decimal"
                grouped
                :maxlength="255"
                :name="`${path}.${s.key}`"
                :label="amountLabel(s)"
                :errors="errors"
                @update:model-value="values[s.key] = String($event ?? '')"
            />
            <Label v-else :for="`${path}.${s.key}`">{{
                s.name ?? $t(s.label)
            }}</Label>
            <textarea
                v-if="s.kind !== 'amount'"
                :id="`${path}.${s.key}`"
                :value="text(s.key)"
                :name="`${path}.${s.key}`"
                :rows="s.kind === 'long' ? 4 : 1"
                :maxlength="s.kind === 'long' ? 5000 : 255"
                dir="auto"
                class="w-full rounded-input border border-input bg-transparent px-3 py-2 text-sm shadow-xs focus-visible:ring-[3px] focus-visible:ring-ring focus-visible:outline-hidden"
                :aria-invalid="errors[`${path}.${s.key}`] ? true : undefined"
                @input="
                    values[s.key] = ($event.target as HTMLTextAreaElement).value
                "
            />
            <p
                v-if="!disabled && s.words !== false"
                class="flex flex-wrap items-center gap-1 text-sm text-muted-foreground"
            >
                {{ $t('automation:words') }}
                <button
                    v-for="w in trigger.words"
                    :key="w.value"
                    type="button"
                    class="min-h-6 rounded border px-1.5 hover:bg-accent focus-visible:ring-[3px] focus-visible:ring-ring focus-visible:outline-hidden"
                    @click="values[s.key] = `${text(s.key)}{{${w.value}}}`"
                >
                    <bdi>{{ w.text }}</bdi>
                </button>
            </p>
            <p
                v-if="text(s.key).includes('{task.title}')"
                class="text-sm text-muted-foreground"
                role="note"
            >
                {{ $t('automation:words_customer') }}
            </p>
            <InputError
                v-if="s.kind !== 'amount'"
                :message="errors[`${path}.${s.key}`]"
            />
        </div>
    </template>
</template>
