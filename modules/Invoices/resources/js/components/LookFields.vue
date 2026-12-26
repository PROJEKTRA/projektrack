<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
// The choices of a look that is not the one of the company (S-1704, S-1853).
import { computed } from 'vue';
import InputError from '@/components/InputError.vue';
import SelectField from '@/components/SelectField.vue';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { t } from '@/i18n/strings';

const look = defineModel<{
    color: string;
    font: string;
    size: string;
    logo_position: string;
    logo_size: string;
    header_line: string;
    footer_line: string;
}>({ required: true });

const props = defineProps<{
    /** Makes the ids of the fields unique on the page. */
    id: string;
    errors: Record<string, string | undefined>;
    choices: {
        font: string[];
        size: string[];
        logo_position: string[];
        logo_size: string[];
    };
}>();

const options = (values: string[], name: (value: string) => string) => [
    { value: '', text: name('') },
    ...values.map((value) => ({ value, text: name(value) })),
];
const sized = (values: string[]) =>
    options(values, (v) => t(`invoices:design.${v || 'medium'}`));
const selects = computed(() => [
    {
        name: 'font' as const,
        options: options(props.choices.font, (v) =>
            t(`invoices:design.font_${v || 'sans'}`),
        ),
    },
    { name: 'size' as const, options: sized(props.choices.size) },
    {
        name: 'logo_position' as const,
        options: options(props.choices.logo_position, (v) =>
            t(`invoices:design.at_${v || 'start'}`),
        ),
    },
    { name: 'logo_size' as const, options: sized(props.choices.logo_size) },
]);
</script>

<template>
    <div class="space-y-4">
        <div class="grid gap-4 @md:grid-cols-2">
            <SelectField
                v-for="select in selects"
                :key="select.name"
                v-model="look[select.name]"
                :name="select.name"
                :label="$t(`invoices:design.${select.name}`)"
                :options="select.options"
                :errors="errors"
            />
        </div>
        <div class="grid gap-1.5">
            <Label :for="`color-${id}`">{{
                $t('invoices:design.color')
            }}</Label>
            <div class="flex flex-wrap items-center gap-2">
                <input
                    :id="`color-${id}`"
                    type="color"
                    class="h-10 w-16 rounded-input border border-input"
                    :value="look.color || '#0e285c'"
                    @input="
                        look.color = ($event.target as HTMLInputElement).value
                    "
                />
                <bdi v-if="look.color" class="text-sm">{{ look.color }}</bdi>
                <Button
                    v-if="look.color"
                    type="button"
                    variant="ghost"
                    class="min-h-10"
                    @click="look.color = ''"
                    >{{ $t('invoices:design.color_reset') }}</Button
                >
            </div>
            <p class="text-sm text-muted-foreground">
                {{ $t('invoices:design.color_help') }}
            </p>
            <InputError :message="errors.color" />
        </div>
        <p class="text-sm text-muted-foreground">
            {{ $t('invoices:design.lines_help') }}
        </p>
        <div
            v-for="name in ['header_line', 'footer_line'] as const"
            :key="name"
            class="grid gap-1.5"
        >
            <Label :for="`${name}-${id}`">{{
                $t(`invoices:design.${name}`)
            }}</Label>
            <textarea
                :id="`${name}-${id}`"
                v-model="look[name]"
                rows="4"
                maxlength="200"
                dir="auto"
                class="block w-full rounded-input border border-input bg-transparent px-3 py-2 text-sm shadow-xs focus-visible:ring-[3px] focus-visible:ring-ring focus-visible:outline-hidden"
            />
            <InputError :message="errors[name]" />
        </div>
    </div>
</template>
