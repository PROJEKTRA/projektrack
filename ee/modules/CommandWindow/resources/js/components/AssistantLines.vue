<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    Proprietary. Not part of the Community Edition.
-->
<script setup lang="ts">
// The items of a proposed quote or invoice (S-1862).
import { Plus, X } from '@lucide/vue';
import InputError from '@/components/InputError.vue';
import SelectField from '@/components/SelectField.vue';
import TextField from '@/components/TextField.vue';
import { Button } from '@/components/ui/button';
import type { Line, Option } from '../talk';

const props = defineProps<{
    name: string;
    label: string;
    units: Option[];
    errors: Record<string, string>;
}>();
const lines = defineModel<Line[]>({ required: true });

function change(at: number, key: keyof Line, value: string): void {
    lines.value = lines.value.map((line, i) =>
        i === at ? { ...line, [key]: value } : line,
    );
}

/** The program calls the price of a line "unit_price". */
const errorsOf = (at: number, key: keyof Line) => ({
    [key]:
        props.errors[`${props.name}.${at}.${key}`] ??
        (key === 'price'
            ? props.errors[`${props.name}.${at}.unit_price`]
            : undefined),
});

const add = () =>
    (lines.value = [
        ...lines.value,
        {
            description: '',
            quantity: '',
            unit: props.units[0]?.value ?? '',
            price: '',
        },
    ]);
</script>

<template>
    <fieldset class="space-y-3 sm:col-span-2">
        <legend class="text-sm font-medium">{{ label }}</legend>
        <div
            v-for="(line, i) in lines"
            :key="i"
            class="grid grid-cols-2 items-start gap-3 rounded-md border p-3 sm:grid-cols-[1fr_1fr_1fr_auto]"
            data-test="assistant-line"
        >
            <div class="col-span-2 sm:col-span-4">
                <TextField
                    :name="`${name}.${i}.description`"
                    :label="$t('command_window:line_description')"
                    :errors="{
                        [`${name}.${i}.description`]: errorsOf(i, 'description')
                            .description,
                    }"
                    :maxlength="500"
                    :model-value="line.description ?? ''"
                    required
                    @update:model-value="
                        change(i, 'description', String($event ?? ''))
                    "
                />
            </div>
            <p
                v-if="line.source"
                class="col-span-2 text-xs break-words text-muted-foreground sm:col-span-4"
                data-test="assistant-source"
            >
                {{
                    $t('command_window:document.source', { text: line.source })
                }}
            </p>
            <TextField
                :name="`${name}.${i}.quantity`"
                :label="$t('command_window:line_quantity')"
                :errors="{
                    [`${name}.${i}.quantity`]: errorsOf(i, 'quantity').quantity,
                }"
                :model-value="line.quantity ?? ''"
                inputmode="decimal"
                required
                @update:model-value="
                    change(i, 'quantity', String($event ?? ''))
                "
            />
            <SelectField
                :name="`${name}.${i}.unit`"
                :label="$t('command_window:line_unit')"
                :errors="{ [`${name}.${i}.unit`]: errorsOf(i, 'unit').unit }"
                :options="
                    line.unit
                        ? units
                        : [
                              {
                                  value: '',
                                  text: $t('command_window:choose'),
                              },
                              ...units,
                          ]
                "
                :model-value="line.unit ?? ''"
                required
                @update:model-value="change(i, 'unit', $event)"
            />
            <TextField
                :name="`${name}.${i}.price`"
                :label="$t('command_window:line_price')"
                :errors="{ [`${name}.${i}.price`]: errorsOf(i, 'price').price }"
                :model-value="line.price ?? ''"
                inputmode="decimal"
                required
                @update:model-value="change(i, 'price', String($event ?? ''))"
            />
            <Button
                type="button"
                variant="ghost"
                size="icon"
                class="size-10 self-end"
                :aria-label="
                    $t('command_window:line_remove', { number: i + 1 })
                "
                @click="lines = lines.filter((_, at) => at !== i)"
                ><X class="size-4" aria-hidden="true"
            /></Button>
        </div>
        <InputError :message="errors[name]" />
        <Button type="button" variant="outline" class="h-10" @click="add"
            ><Plus class="size-4" aria-hidden="true" />{{
                $t('command_window:line_add')
            }}</Button
        >
    </fieldset>
</template>
