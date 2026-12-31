<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { computed, watch } from 'vue';
import ContractController from '@/actions/Modules/Projects/Http/ContractController';
import FormDialog from '@/components/FormDialog.vue';
import RatesInForce from '@/components/RatesInForce.vue';
import SelectField from '@/components/SelectField.vue';
import TextField from '@/components/TextField.vue';
import { t } from '@/i18n/strings';
import { formatHours } from '@/lib/hours';
import OwnFields from './OwnFields.vue';
import { fieldValues } from '../customFields';
import { formatMinor } from '@/lib/money';
import { readBudget } from '../money';
import type { ContractData, CustomField } from '../types';

const props = defineProps<{
    projectId: string;
    contract: ContractData | null;
    types: string[];
    /** Whether the hour budget may be seen (projects.budget.view, BL-124). */
    money: boolean;
    /** The currency of the budget of money for who may see values as well, else null (S-1826). */
    currency?: string | null;
    /** Own fields of the company on contracts (S-1812). */
    fields?: CustomField[];
    /** What an empty rounding or minimum takes: the client, else the company (S-1836). */
    clientRounding: { rounding: number; minimum: number };
}>();
const open = defineModel<boolean>('open', { required: true });

function values() {
    const c = props.contract;

    return {
        number: c?.number ?? '',
        contract_type: c?.contract_type ?? 'time_and_material',
        status: c?.status ?? 'active',
        start_date: c?.start_date ?? null,
        end_date: c?.end_date ?? null,
        budget_minutes:
            c?.budget_minutes == null ? '' : formatHours(c.budget_minutes),
        budget_minor:
            c?.budget_minor == null || !props.currency
                ? ''
                : formatMinor(c.budget_minor, props.currency),
        budget_warnings: (c?.budget_warnings ?? [70, 90, 100]).join(', '),
        rounding_minutes: String(c?.rounding_minutes ?? ''),
        minimum_minutes: String(c?.minimum_minutes ?? ''),
        fields: fieldValues(props.fields, c?.fields),
    };
}

const form = useForm(values());
const errors = computed(
    () => form.errors as Record<string, string | undefined>,
);
const roundings = computed(() => [
    {
        value: '',
        text: t('projects:rounding.as_customer', {
            minutes: props.clientRounding.rounding,
        }),
    },
    ...['1', '5', '6', '10', '15', '30', '60'].map((value) => ({
        value,
        text: value,
    })),
]);

watch(open, (shown) => {
    if (shown) {
        form.defaults(values());
        form.reset();
        form.clearErrors();
    }
});

/** What is no number stays as typed: the server names the mistake. */
function percents(text: string): (number | string)[] {
    return text
        .split(/[,;،\s]+/)
        .filter((part) => part !== '')
        .map((part) => (/^\d+$/.test(part) ? Number(part) : part));
}

function submit(): void {
    // What cannot be read stays in the dialog as an error and is never sent.
    const budget = readBudget(
        {
            ...(!props.contract || props.money
                ? { budget_minutes: form.budget_minutes }
                : {}),
            ...(props.money && props.currency
                ? { budget_minor: form.budget_minor }
                : {}),
        },
        props.currency ?? '',
    );
    form.clearErrors('budget_minutes', 'budget_minor');

    if (Object.keys(budget.errors).length > 0) {
        form.setError(budget.errors);

        return;
    }

    // The hour budget of an existing contract only from those who may see it: the server
    // refuses it otherwise (BL-124).
    const request = form.transform(
        // eslint-disable-next-line @typescript-eslint/no-unused-vars
        ({ budget_minutes, budget_minor, budget_warnings, ...data }) => ({
            ...data,
            ...budget.values,
            ...(!props.contract || props.money
                ? { budget_warnings: percents(budget_warnings) }
                : {}),
        }),
    );
    const then = {
        preserveScroll: true,
        onSuccess: () => (open.value = false),
    };

    if (props.contract) {
        request.put(
            ContractController.update.url([props.projectId, props.contract.id]),
            then,
        );
    } else {
        request.post(ContractController.store.url(props.projectId), then);
    }
}
</script>

<template>
    <FormDialog
        v-model:open="open"
        :title="
            $t(contract ? 'projects:edit_contract' : 'projects:new_contract')
        "
        :save="$t('projects:save')"
        :processing="form.processing"
        @submit="submit"
    >
        <TextField
            v-model="form.number"
            name="number"
            :label="$t('projects:field.number')"
            :errors="errors"
            required
        />
        <SelectField
            v-model="form.contract_type"
            name="contract_type"
            :label="$t('projects:field.contract_type')"
            :hint="$t('core:what.hint.contract_type')"
            :errors="errors"
            :options="
                types.map((value) => ({
                    value,
                    text: t(`projects:contract.${value}`),
                }))
            "
        />
        <SelectField
            v-model="form.status"
            name="status"
            :label="$t('projects:field.status')"
            :errors="errors"
            :options="
                ['active', 'closed'].map((value) => ({
                    value,
                    text: t(`projects:status.${value}`),
                }))
            "
        />
        <TextField
            v-if="!contract || money"
            v-model="form.budget_minutes"
            name="budget_minutes"
            :label="$t('projects:field.budget_hours')"
            :hint="$t('projects:hint.budget_hours')"
            :errors="errors"
        />
        <TextField
            v-if="money && currency"
            v-model="form.budget_minor"
            name="budget_minor"
            inputmode="decimal"
            :label="`${$t('projects:field.budget')} · ${currency}`"
            :hint="$t('projects:hint.contract_money')"
            :errors="errors"
        />
        <TextField
            v-if="!contract || money"
            v-model="form.budget_warnings"
            name="budget_warnings"
            :label="$t('projects:field.budget_warnings')"
            :hint="$t('projects:hint.budget_warnings')"
            :errors="errors"
        />
        <TextField
            v-model="form.start_date"
            name="start_date"
            type="date"
            :label="$t('projects:field.start_date')"
            :errors="errors"
        />
        <TextField
            v-model="form.end_date"
            name="end_date"
            type="date"
            :label="$t('projects:field.end_date')"
            :errors="errors"
        />
        <SelectField
            v-model="form.rounding_minutes"
            name="rounding_minutes"
            :label="$t('projects:field.rounding')"
            :hint="$t('projects:hint.rounding')"
            :errors="errors"
            :options="roundings"
        />
        <TextField
            v-model="form.minimum_minutes"
            name="minimum_minutes"
            type="number"
            :label="$t('projects:field.minimum')"
            :hint="$t('projects:hint.minimum')"
            :placeholder="
                $t('projects:rounding.as_customer', {
                    minutes: clientRounding.minimum,
                })
            "
            :errors="errors"
        />
        <p class="text-sm text-muted-foreground sm:col-span-2">
            {{ $t('projects:rounding.contract_note') }}
        </p>
        <OwnFields
            v-model="form.fields"
            :fields="fields ?? []"
            :errors="errors"
        />
        <RatesInForce
            v-if="contract?.rates"
            class="sm:col-span-2"
            :rates="contract.rates"
        />
    </FormDialog>
</template>
