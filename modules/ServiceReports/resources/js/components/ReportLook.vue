<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { computed } from 'vue';
import SelectField from '@/components/SelectField.vue';
import { t } from '@/i18n/strings';
import type { Look } from '../look';

const props = defineProps<{
    amounts: boolean;
    /** A report on a person always names them. */
    person: boolean;
    /** Over several projects. */
    wide: boolean;
    /** The name of the customer; empty where the report has none. */
    company: string;
    languages: { value: string; text: string }[];
    errors: Record<string, string | undefined>;
}>();
const look = defineModel<Look>('look', { required: true });
const keep = defineModel<boolean>('keep', { required: true });

const stays = (column: string) =>
    (column === 'package' && (props.amounts || props.wide)) ||
    (column === 'user' && props.person);
const shows = (column: string) =>
    stays(column) || look.value.columns.includes(column);

function toggle(column: string, on: boolean): void {
    const columns = look.value.columns.filter((c) => c !== column);
    look.value = {
        ...look.value,
        columns: on ? [...columns, column] : columns,
        // Without the names there is no group by person.
        group:
            column === 'user' && !on && look.value.group === 'user'
                ? null
                : look.value.group,
    };
}

const groups = computed(() => [
    { value: 'none', text: t('service_reports:look.group_none') },
    ...['project', 'package', 'user', 'role', 'category']
        .filter(
            (g) =>
                (g !== 'project' || props.wide) && (g !== 'user' || shows(g)),
        )
        .map((g) => ({ value: g, text: t(`service_reports:column.${g}`) })),
]);
const group = computed({
    get: () =>
        groups.value.some((g) => g.value === look.value.group)
            ? (look.value.group ?? 'none')
            : 'none',
    set: (value: string) =>
        (look.value = {
            ...look.value,
            group: value === 'none' ? null : value,
        }),
});
const orders = ['date', 'date_desc'].map((value) => ({
    value,
    text: t(`service_reports:look.order_${value}`),
}));
const order = computed({
    get: () => look.value.order,
    set: (value: string) => (look.value = { ...look.value, order: value }),
});
const locale = computed({
    get: () => look.value.locale ?? 'customer',
    set: (value: string) =>
        (look.value = {
            ...look.value,
            locale: value === 'customer' ? null : value,
        }),
});
</script>

<template>
    <details
        class="rounded-lg border p-3 sm:col-span-2"
        data-test="report-look"
    >
        <summary class="cursor-pointer text-sm font-medium">
            {{ $t('service_reports:look.title') }}
        </summary>
        <div class="mt-3 grid gap-4 sm:grid-cols-2">
            <fieldset class="space-y-1 text-sm sm:col-span-2">
                <legend class="font-medium">
                    {{ $t('service_reports:look.columns') }}
                </legend>
                <div class="flex flex-wrap gap-x-4">
                    <label
                        v-for="c in ['user', 'package', 'role', 'category']"
                        :key="c"
                        class="flex min-h-10 items-center gap-2"
                        ><input
                            type="checkbox"
                            :data-test="`look-${c}`"
                            :checked="shows(c)"
                            :disabled="stays(c)"
                            @change="
                                toggle(
                                    c,
                                    ($event.target as HTMLInputElement).checked,
                                )
                            "
                        />{{ $t(`service_reports:column.${c}`) }}</label
                    >
                </div>
                <p class="text-muted-foreground">
                    {{ $t('service_reports:look.fixed') }}
                    <template v-if="amounts">{{
                        $t('service_reports:look.amounts')
                    }}</template>
                    <template v-if="!shows('user')">{{
                        $t('service_reports:look.names')
                    }}</template>
                </p>
            </fieldset>
            <SelectField
                v-model="group"
                name="look.group"
                :label="$t('service_reports:look.group')"
                :errors="errors"
                :options="groups"
            />
            <SelectField
                v-model="order"
                name="look.order"
                :label="$t('service_reports:look.order')"
                :errors="errors"
                :options="orders"
            />
            <SelectField
                v-model="locale"
                name="look.locale"
                :label="$t('service_reports:look.locale')"
                :errors="errors"
                :options="[
                    {
                        value: 'customer',
                        text: $t('service_reports:look.locale_customer'),
                    },
                    ...languages,
                ]"
            />
            <p
                v-if="amounts && look.locale !== null"
                class="text-sm text-muted-foreground sm:col-span-2"
                role="status"
                data-test="look-language"
            >
                {{ $t('service_reports:look.language_invoice') }}
            </p>
            <label
                v-if="company"
                class="flex min-h-10 items-center gap-2 text-sm sm:col-span-2"
                ><input
                    v-model="keep"
                    type="checkbox"
                    data-test="keep-look"
                />{{ $t('service_reports:look.keep', { company }) }}</label
            >
        </div>
    </details>
</template>
