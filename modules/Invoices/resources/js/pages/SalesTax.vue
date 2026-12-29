<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { Head, useForm } from '@inertiajs/vue3';
import { Percent } from '@lucide/vue';
import { computed, ref } from 'vue';
import SalesTaxController from '@/actions/Modules/Invoices/Http/SalesTaxController';
import EmptyState from '@/components/EmptyState.vue';
import FormDialog from '@/components/FormDialog.vue';
import Heading from '@/components/Heading.vue';
import SelectField from '@/components/SelectField.vue';
import TextField from '@/components/TextField.vue';
import { Button } from '@/components/ui/button';
import { formatDay, formatNumber } from '@/i18n/formats';
import { t } from '@/i18n/strings';
import InvoiceTabs from '../components/InvoiceTabs.vue';

type Rate = {
    id: string;
    state: string;
    level: string;
    name: string;
    postal_codes: string | null;
    rate_ppm: number;
    taxes_services: boolean;
    valid_from: string;
    valid_to: string | null;
};

const props = defineProps<{
    rates: Rate[];
    states: Record<string, string>;
    levels: string[];
    today: string;
    canManage: boolean;
}>();

defineOptions({
    layout: () => ({
        breadcrumbs: [
            {
                title: t('invoices:sales_tax.title'),
                href: SalesTaxController.index(),
            },
        ],
    }),
});

const adding = ref(false);
const ending = ref<Rate | null>(null);
const form = useForm({
    state: '',
    level: 'state',
    name: '',
    postal_codes: '',
    rate: '',
    taxes_services: false,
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
    form.transform((d) => ({
        ...d,
        name: d.level === 'state' ? props.states[d.state] : d.name,
        postal_codes: d.level === 'state' ? null : d.postal_codes,
    })).post(SalesTaxController.store.url(), {
        onSuccess: () => {
            adding.value = false;
            form.reset();
        },
    });
}

function stop(): void {
    if (ending.value) {
        end.put(SalesTaxController.end.url(ending.value.id), {
            onSuccess: () => (ending.value = null),
        });
    }
}

function remove(): void {
    if (ending.value) {
        removal.delete(SalesTaxController.destroy.url(ending.value.id), {
            onSuccess: () => (ending.value = null),
        });
    }
}
</script>

<template>
    <Head :title="$t('invoices:sales_tax.title')" />

    <div class="space-y-6 px-4 py-6">
        <div
            class="flex flex-wrap items-start justify-between gap-4 [&>header]:mb-0"
        >
            <Heading
                :title="$t('invoices:sales_tax.title')"
                :description="$t('invoices:sales_tax.description')"
            />
            <Button
                v-if="canManage"
                data-test="new-sales-tax"
                @click="adding = true"
                >{{ $t('invoices:sales_tax.new') }}</Button
            >
        </div>
        <InvoiceTabs current="sales_tax" />
        <EmptyState
            v-if="rates.length === 0"
            :icon="Percent"
            :title="$t('invoices:sales_tax.empty')"
        >
            <Button
                v-if="canManage"
                variant="secondary"
                data-test="new-sales-tax-empty"
                @click="adding = true"
                >{{ $t('invoices:sales_tax.new') }}</Button
            >
        </EmptyState>
        <div v-else class="relative overflow-x-auto rounded-lg border">
            <table class="w-full text-sm">
                <thead class="bg-muted/50 text-muted-foreground">
                    <tr>
                        <th
                            v-for="c in [
                                'state',
                                'level',
                                'name',
                                'rate',
                                'postal_codes',
                                'valid_from',
                                'valid_to',
                            ]"
                            :key="c"
                            scope="col"
                            class="px-3 py-2 text-start font-medium"
                        >
                            {{ $t(`invoices:sales_tax.field.${c}`) }}
                        </th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="r in rates" :key="r.id" class="border-t">
                        <td class="px-3 py-2">
                            <bdi>{{ r.state }}</bdi>
                        </td>
                        <td class="px-3 py-2">
                            {{ $t(`invoices:sales_tax.level.${r.level}`) }}
                        </td>
                        <td class="px-3 py-2">
                            <bdi>{{ r.name }}</bdi>
                            <span
                                v-if="r.taxes_services"
                                class="block text-xs text-muted-foreground"
                                >{{
                                    $t(
                                        'invoices:sales_tax.field.taxes_services',
                                    )
                                }}</span
                            >
                        </td>
                        <td class="px-3 py-2 tabular-nums">
                            <bdi
                                >{{
                                    formatNumber(r.rate_ppm / 10000, 4)
                                        .replace(/([.,]\d*?)0+$/, '$1')
                                        .replace(/[.,]$/, '')
                                }}
                                {{ $t('invoices:sales_tax.percent') }}</bdi
                            >
                        </td>
                        <td class="max-w-64 truncate px-3 py-2">
                            <bdi>{{ r.postal_codes }}</bdi>
                        </td>
                        <td class="px-3 py-2">
                            <bdi>{{ formatDay(r.valid_from) }}</bdi>
                        </td>
                        <td class="px-3 py-2">
                            <bdi v-if="r.valid_to">{{
                                formatDay(r.valid_to)
                            }}</bdi>
                            <Button
                                v-else-if="canManage"
                                size="sm"
                                variant="ghost"
                                :aria-label="`${$t('invoices:sales_tax.end')}: ${r.name}`"
                                @click="ending = r"
                                >{{ $t('invoices:sales_tax.end') }}</Button
                            >
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
    </div>

    <FormDialog
        v-model:open="adding"
        :title="$t('invoices:sales_tax.new')"
        :description="$t('invoices:sales_tax.new_description')"
        :save="$t('invoices:save')"
        :processing="form.processing"
        @submit="save"
    >
        <SelectField
            v-model="form.state"
            name="state"
            :label="$t('invoices:sales_tax.field.state')"
            :errors="errors"
            :options="
                Object.entries(states).map(([value, text]) => ({ value, text }))
            "
        />
        <SelectField
            v-model="form.level"
            name="level"
            :label="$t('invoices:sales_tax.field.level')"
            :errors="errors"
            :options="
                levels.map((value) => ({
                    value,
                    text: $t(`invoices:sales_tax.level.${value}`),
                }))
            "
        />
        <TextField
            v-if="form.level !== 'state'"
            v-model="form.name"
            name="name"
            :maxlength="120"
            :label="$t('invoices:sales_tax.field.name')"
            :errors="errors"
            required
        />
        <TextField
            v-model="form.rate"
            name="rate"
            inputmode="decimal"
            :label="$t('invoices:sales_tax.field.rate')"
            :errors="errors"
            required
        />
        <TextField
            v-if="form.level !== 'state'"
            v-model="form.postal_codes"
            name="postal_codes"
            class="sm:col-span-2"
            :label="$t('invoices:sales_tax.field.postal_codes')"
            :errors="errors"
            required
        />
        <TextField
            v-model="form.valid_from"
            name="valid_from"
            type="date"
            :label="$t('invoices:sales_tax.field.valid_from')"
            :errors="errors"
            required
        />
        <label
            v-if="form.level === 'state'"
            class="flex items-center gap-2 text-sm sm:col-span-2"
            ><input v-model="form.taxes_services" type="checkbox" />{{
                $t('invoices:sales_tax.field.taxes_services')
            }}</label
        >
    </FormDialog>
    <FormDialog
        :open="ending !== null"
        :title="$t('invoices:sales_tax.end')"
        :description="$t('invoices:sales_tax.end_description')"
        :save="$t('invoices:sales_tax.end')"
        :processing="end.processing"
        @update:open="ending = null"
        @submit="stop"
    >
        <TextField
            v-model="end.valid_to"
            name="valid_to"
            type="date"
            :label="$t('invoices:sales_tax.field.valid_to')"
            :errors="endErrors"
            required
        />
        <Button
            type="button"
            variant="secondary"
            class="sm:col-span-2"
            :disabled="removal.processing"
            @click="remove"
            >{{ $t('invoices:sales_tax.delete') }}</Button
        >
    </FormDialog>
</template>
