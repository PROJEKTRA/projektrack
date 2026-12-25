<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { Plus, Trash2, Undo2 } from '@lucide/vue';
import { nextTick, ref, useTemplateRef } from 'vue';
import SelectField from '@/components/SelectField.vue';
import TextField from '@/components/TextField.vue';
import { Button } from '@/components/ui/button';
import { t } from '@/i18n/strings';
import { rateClasses } from '@/lib/rateClasses';

export type Line = {
    description: string;
    quantity: string;
    unit: string;
    unit_price: string;
    rate_class: string;
    /** Percent, as typed. */
    discount?: string | null;
};

const props = defineProps<{
    errors: Record<string, string | undefined>;
    /** Items of the catalogue a line can be taken from: its values are copied, never linked. */
    catalog?: {
        id: string;
        name: string;
        description: string;
        unit: string;
        unit_price: string;
        rate_class: string;
    }[];
    /** Where the server takes no discount on a line. */
    noDiscount?: boolean;
    /** What each line comes to, already written out; empty while it is not known. */
    nets?: string[];
}>();
const lines = defineModel<Line[]>({ required: true });
const picked = ref('');

function fromCatalog(): void {
    const item = props.catalog?.find((c) => c.id === picked.value);
    if (item) {
        lines.value.push({
            description: item.description,
            quantity: '1',
            unit: item.unit,
            unit_price: item.unit_price,
            rate_class: item.rate_class,
        });
    }
    picked.value = '';
}

// The last removed line, kept until it is put back or another is removed.
const removed = ref<{ line: Line; index: number } | null>(null);
const undoButton = useTemplateRef<{ $el: HTMLElement }>('undoButton');

async function remove(index: number): Promise<void> {
    const [line] = lines.value.splice(index, 1);
    removed.value = line ? { line, index } : null;
    // The button that was pressed is gone: focus goes to the way back.
    await nextTick();
    undoButton.value?.$el.focus();
}

function undo(): void {
    if (removed.value) {
        lines.value.splice(removed.value.index, 0, removed.value.line);
        removed.value = null;
    }
}
</script>

<template>
    <div class="@container space-y-4 sm:col-span-2">
        <div
            v-for="(line, i) in lines"
            :key="i"
            class="grid gap-3 rounded-lg border p-3 @sm:grid-cols-2 @lg:grid-cols-4"
        >
            <TextField
                v-model="line.description"
                class="@sm:col-span-2 @lg:col-span-4"
                :name="`lines.${i}.description`"
                :label="$t('invoices:field.description')"
                :errors="errors"
                required
            />
            <TextField
                v-model="line.quantity"
                :name="`lines.${i}.quantity`"
                inputmode="decimal"
                :label="$t('invoices:field.quantity')"
                :errors="errors"
                required
            />
            <SelectField
                v-model="line.unit"
                :name="`lines.${i}.unit`"
                :label="$t('invoices:field.unit')"
                :errors="errors"
                :options="
                    ['piece', 'hour', 'day', 'flat'].map((value) => ({
                        value,
                        text: t(`invoices:unit.${value}`),
                    }))
                "
            />
            <TextField
                v-model="line.unit_price"
                :name="`lines.${i}.unit_price`"
                inputmode="decimal"
                :label="$t('invoices:field.unit_price')"
                :errors="errors"
                required
            />
            <TextField
                v-if="!noDiscount"
                :model-value="line.discount ?? ''"
                :name="`lines.${i}.discount`"
                inputmode="decimal"
                :label="$t('invoices:field.discount')"
                :errors="errors"
                @update:model-value="line.discount = String($event ?? '')"
            />
            <SelectField
                v-model="line.rate_class"
                class="@lg:col-span-2"
                :name="`lines.${i}.rate_class`"
                :label="$t('invoices:field.rate_class')"
                :errors="errors"
                :options="rateClasses()"
            />
            <Button
                type="button"
                size="sm"
                variant="ghost"
                data-test="remove-line"
                @click="remove(i)"
                ><Trash2 class="size-4" />{{ $t('invoices:remove') }}</Button
            >
            <p
                v-if="nets?.[i]"
                class="self-center text-end text-sm tabular-nums"
                data-test="line-net"
            >
                <span class="text-muted-foreground"
                    >{{ $t('invoices:field.net') }}:</span
                >
                <bdi>{{ nets[i] }}</bdi>
            </p>
        </div>
        <div
            v-if="removed"
            role="status"
            class="flex flex-wrap items-center gap-3 rounded-lg border bg-muted/50 px-3 py-2 text-sm"
        >
            <span>{{ $t('invoices:line_removed') }}</span>
            <Button
                ref="undoButton"
                type="button"
                size="sm"
                variant="secondary"
                data-test="undo-remove-line"
                @click="undo"
                ><Undo2 class="size-4" />{{ $t('invoices:undo') }}</Button
            >
        </div>
        <Button
            type="button"
            size="sm"
            variant="secondary"
            @click="
                lines.push({
                    description: '',
                    quantity: '1',
                    unit: 'piece',
                    unit_price: '',
                    rate_class: 'standard',
                })
            "
            ><Plus class="size-4" />{{ $t('invoices:add_line') }}</Button
        >
        <SelectField
            v-if="catalog?.length"
            v-model="picked"
            name="catalog_item"
            data-test="catalog-pick"
            :label="$t('invoices:catalog.add')"
            :errors="{}"
            :options="[
                { value: '', text: '' },
                ...catalog.map((c) => ({ value: c.id, text: c.name })),
            ]"
            @update:model-value="fromCatalog"
        />
        <slot />
    </div>
</template>
