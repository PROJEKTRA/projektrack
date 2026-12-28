<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { Head, useForm } from '@inertiajs/vue3';
import { Coins } from '@lucide/vue';
import { computed, ref } from 'vue';
import ExpenseRateController from '@/actions/Modules/Expenses/Http/ExpenseRateController';
import CurrencyField from '@/components/CurrencyField.vue';
import EmptyState from '@/components/EmptyState.vue';
import FormDialog from '@/components/FormDialog.vue';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import SelectField from '@/components/SelectField.vue';
import TextField from '@/components/TextField.vue';
import { Button } from '@/components/ui/button';
import { formatDay } from '@/i18n/formats';
import { t } from '@/i18n/strings';
import { inMiles } from '@/lib/miles';
import ExpenseTabs from '../components/ExpenseTabs.vue';
import { decimal } from '../figures';
import type { Rate, Tabs } from '../types';

const props = defineProps<{
    rates: Rate[];
    types: string[];
    currency: string;
    today: string;
    tabs: Tabs;
}>();

defineOptions({
    layout: () => ({
        breadcrumbs: [
            {
                title: t('expenses:rates.title'),
                href: ExpenseRateController.index(),
            },
        ],
    }),
});

const adding = ref(false);
const ending = ref<Rate | null>(null);
const form = useForm({
    type: 'mileage',
    name: '',
    rate: '',
    currency: props.currency,
    valid_from: props.today,
});
const end = useForm({ valid_to: props.today });
const removal = useForm({});
const errors = computed(
    () => form.errors as Record<string, string | undefined>,
);
const endErrors = computed(
    () => end.errors as Record<string, string | undefined>,
);

function save(): void {
    form.post(ExpenseRateController.store.url(), {
        onSuccess: () => {
            adding.value = false;
            form.reset();
        },
    });
}

function stop(): void {
    if (ending.value) {
        end.put(ExpenseRateController.end.url(ending.value.id), {
            onSuccess: () => (ending.value = null),
        });
    }
}

function remove(): void {
    if (ending.value) {
        removal.delete(ExpenseRateController.destroy.url(ending.value.id), {
            onSuccess: () => (ending.value = null),
        });
    }
}
</script>

<template>
    <Head :title="$t('expenses:rates.title')" />

    <div class="space-y-6 px-4 py-6">
        <div
            class="flex flex-wrap items-start justify-between gap-4 [&>header]:mb-0"
        >
            <Heading
                :title="$t('expenses:rates.title')"
                :description="$t('expenses:rates.description')"
            />
            <Button data-test="new-rate" @click="adding = true">{{
                $t('expenses:rates.new')
            }}</Button>
        </div>
        <ExpenseTabs :tabs="tabs" current="rates" />
        <EmptyState
            v-if="rates.length === 0"
            :icon="Coins"
            :title="$t('expenses:rates.empty')"
        >
            <Button
                variant="secondary"
                data-test="new-rate-empty"
                @click="adding = true"
                >{{ $t('expenses:rates.new') }}</Button
            >
        </EmptyState>
        <div v-else class="relative overflow-x-auto rounded-lg border">
            <table class="w-full text-sm">
                <thead class="bg-muted/50 text-muted-foreground">
                    <tr>
                        <th
                            v-for="c in [
                                'type',
                                'name',
                                'rate',
                                'valid_from',
                                'valid_to',
                            ]"
                            :key="c"
                            scope="col"
                            class="px-3 py-2 text-start font-medium"
                        >
                            {{ $t(`expenses:field.${c}`) }}
                        </th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="r in rates" :key="r.id" class="border-t">
                        <td class="px-3 py-2">
                            {{ $t(`expenses:type.${r.type}`) }}
                        </td>
                        <td class="px-3 py-2">
                            <bdi>{{ r.name }}</bdi>
                        </td>
                        <td class="px-3 py-2 tabular-nums">
                            <bdi>{{ decimal(r.rate, 2) }} {{ r.currency }}</bdi>
                        </td>
                        <td class="px-3 py-2">
                            <bdi>{{ formatDay(r.valid_from) }}</bdi>
                        </td>
                        <td class="px-3 py-2">
                            <bdi v-if="r.valid_to">{{
                                formatDay(r.valid_to)
                            }}</bdi>
                            <Button
                                v-else
                                size="sm"
                                variant="ghost"
                                :aria-label="`${$t('expenses:rates.end')}: ${r.name}`"
                                @click="
                                    removal.clearErrors();
                                    ending = r;
                                "
                                >{{ $t('expenses:rates.end') }}</Button
                            >
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
    </div>

    <FormDialog
        v-model:open="adding"
        :title="$t('expenses:rates.new')"
        :save="$t('expenses:save')"
        :processing="form.processing"
        @submit="save"
    >
        <SelectField
            v-model="form.type"
            name="type"
            :label="$t('expenses:field.type')"
            :errors="errors"
            :options="
                types.map((value) => ({
                    value,
                    text: $t(`expenses:type.${value}`),
                }))
            "
        />
        <TextField
            v-model="form.name"
            name="name"
            :maxlength="120"
            :label="$t('expenses:field.name')"
            :errors="errors"
            required
        />
        <TextField
            v-model="form.rate"
            name="rate"
            inputmode="decimal"
            :label="$t(inMiles(`expenses:rates.per.${form.type}`))"
            :errors="errors"
            required
        />
        <CurrencyField
            v-model="form.currency"
            name="currency"
            :label="$t('expenses:field.currency')"
            :errors="errors"
        />
        <TextField
            v-model="form.valid_from"
            name="valid_from"
            type="date"
            :label="$t('expenses:field.valid_from')"
            :errors="errors"
            required
        />
    </FormDialog>

    <FormDialog
        :open="ending !== null"
        :title="$t('expenses:rates.end')"
        :description="$t('expenses:rates.end_description')"
        :save="$t('expenses:rates.end')"
        :processing="end.processing"
        @update:open="ending = null"
        @submit="stop"
    >
        <TextField
            v-model="end.valid_to"
            name="valid_to"
            type="date"
            :label="$t('expenses:field.valid_to')"
            :errors="endErrors"
            required
        />
        <div class="space-y-2 text-sm sm:col-span-2">
            <p class="text-muted-foreground">
                {{ $t('expenses:rates.delete_help') }}
            </p>
            <Button
                type="button"
                variant="secondary"
                :disabled="removal.processing"
                data-test="delete-rate"
                @click="remove"
                >{{ $t('expenses:rates.delete') }}</Button
            >
            <InputError
                :message="(removal.errors as Record<string, string>).rate"
            />
        </div>
    </FormDialog>
</template>
