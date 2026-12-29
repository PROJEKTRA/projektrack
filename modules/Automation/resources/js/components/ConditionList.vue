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
import { t } from '@/i18n/strings';
import { withGone } from '../types';
import type { Condition, Field } from '../types';

/** Conditions of a rule on something without a query: field, comparison, value (S-1760). */
const props = defineProps<{
    fields: Field[];
    errors: Record<string, string | undefined>;
    disabled?: boolean;
}>();
const conditions = defineModel<Condition[]>({ required: true });

const fieldOf = (c: Condition) => props.fields.find((f) => f.key === c.field);
const listOf = (c: Condition) => (Array.isArray(c.value) ? c.value : []);

function fresh(field: Field | undefined): Condition {
    if (field?.kind === 'window') {
        return {
            field: field.key,
            op: 'is',
            value: ['1', '2', '3', '4', '5'],
            from: '08:00',
            to: '16:00',
            holidays: false,
        };
    }

    return {
        field: field?.key ?? '',
        op: field?.kind === 'choices' ? 'is' : 'min',
        value: field?.kind === 'choices' ? [] : '',
        ...(field?.kind === 'money'
            ? { currency: field.options?.[0]?.value ?? '' }
            : {}),
    };
}

function change(index: number, change: Partial<Condition>): void {
    conditions.value = conditions.value.map((c, i) =>
        i === index ? { ...c, ...change } : c,
    );
}

function choose(index: number, key: string): void {
    conditions.value = conditions.value.map((c, i) =>
        i === index ? fresh(props.fields.find((f) => f.key === key)) : c,
    );
}

function offered(c: Condition) {
    return [
        ...props.fields.map((f) => ({ value: f.key, text: t(f.label) })),
        // Not for this person, or gone since the rule was saved.
        ...(fieldOf(c) ? [] : [{ value: c.field, text: t('automation:gone') }]),
    ];
}

const comparisons = (c: Condition) =>
    (Array.isArray(c.value) ? ['is', 'not'] : ['min', 'below']).map((op) => ({
        value: op,
        text: t(
            c.from === undefined
                ? `automation:op.${op}`
                : `automation:op.${op === 'is' ? 'inside' : 'outside'}`,
        ),
    }));
</script>

<template>
    <div class="space-y-3">
        <ul v-if="conditions.length > 0" class="space-y-3">
            <li
                v-for="(c, i) in conditions"
                :key="i"
                class="grid gap-4 rounded-lg border p-4 sm:grid-cols-2 lg:grid-cols-4"
                data-test="condition"
            >
                <SelectField
                    :model-value="c.field"
                    :name="`conditions.${i}.field`"
                    :label="$t('automation:condition', { n: i + 1 })"
                    :errors="errors"
                    :options="offered(c)"
                    @update:model-value="choose(i, $event)"
                />
                <SelectField
                    :model-value="c.op"
                    :name="`conditions.${i}.op`"
                    :label="$t('automation:condition_op')"
                    :errors="errors"
                    :options="comparisons(c)"
                    @update:model-value="change(i, { op: $event })"
                />
                <template v-if="!Array.isArray(c.value)">
                    <TextField
                        :model-value="c.value"
                        :name="`conditions.${i}.value`"
                        :label="$t('automation:condition_value')"
                        :errors="errors"
                        inputmode="decimal"
                        :maxlength="12"
                        @update:model-value="
                            change(i, { value: String($event ?? '') })
                        "
                    />
                    <SelectField
                        v-if="c.currency !== undefined"
                        :model-value="c.currency"
                        :name="`conditions.${i}.currency`"
                        :label="$t('automation:condition_currency')"
                        :errors="errors"
                        :options="
                            fieldOf(c)?.options ?? [
                                { value: c.currency, text: c.currency },
                            ]
                        "
                        @update:model-value="change(i, { currency: $event })"
                    />
                </template>
                <fieldset v-else class="sm:col-span-2 lg:col-span-4">
                    <legend class="mb-1.5 text-sm font-medium">
                        {{ $t('automation:condition_value') }}
                    </legend>
                    <div
                        class="grid max-h-44 gap-1 overflow-y-auto rounded-md border p-2 sm:grid-cols-2"
                    >
                        <label
                            v-for="o in withGone(
                                fieldOf(c)?.options ?? [],
                                listOf(c),
                            )"
                            :key="o.value"
                            class="flex items-center gap-2 text-sm pointer-coarse:min-h-10"
                        >
                            <input
                                type="checkbox"
                                class="size-4"
                                :checked="listOf(c).includes(o.value)"
                                @change="
                                    change(i, {
                                        value: (
                                            $event.target as HTMLInputElement
                                        ).checked
                                            ? [...listOf(c), o.value]
                                            : listOf(c).filter(
                                                  (v) => v !== o.value,
                                              ),
                                    })
                                "
                            />
                            <bdi>{{ o.text }}</bdi>
                        </label>
                    </div>
                    <InputError :message="errors[`conditions.${i}.value`]" />
                </fieldset>
                <template v-if="c.from !== undefined">
                    <TextField
                        v-for="end in ['from', 'to'] as const"
                        :key="end"
                        type="time"
                        :model-value="
                            c[end] === '24:00' ? '00:00' : (c[end] ?? '')
                        "
                        :name="`conditions.${i}.${end}`"
                        :label="$t(`automation:window_${end}`)"
                        :errors="errors"
                        @update:model-value="
                            change(i, { [end]: String($event ?? '') })
                        "
                    />
                    <label
                        class="flex items-center gap-2 text-sm sm:col-span-2 pointer-coarse:min-h-10"
                    >
                        <input
                            type="checkbox"
                            class="size-4"
                            :checked="c.holidays === true"
                            @change="
                                change(i, {
                                    holidays: (
                                        $event.target as HTMLInputElement
                                    ).checked,
                                })
                            "
                        />
                        {{ $t('automation:window_on_holidays') }}
                    </label>
                    <p
                        class="text-sm text-muted-foreground sm:col-span-2 lg:col-span-4"
                    >
                        {{ $t('automation:window_hint') }}
                    </p>
                </template>
                <div
                    v-if="!disabled"
                    class="flex items-end justify-end sm:col-span-2 lg:col-span-4"
                >
                    <Button
                        type="button"
                        size="icon"
                        variant="ghost"
                        :aria-label="
                            $t('automation:remove_condition', { n: i + 1 })
                        "
                        @click="
                            conditions = conditions.filter((_, x) => x !== i)
                        "
                        ><X class="size-4" aria-hidden="true"
                    /></Button>
                </div>
            </li>
        </ul>
        <InputError :message="errors.conditions" />
        <Button
            v-if="!disabled && fields.length > 0"
            type="button"
            size="sm"
            variant="outline"
            data-test="add-condition"
            @click="conditions = [...conditions, fresh(fields[0])]"
            >{{ $t('automation:add_condition') }}</Button
        >
    </div>
</template>
