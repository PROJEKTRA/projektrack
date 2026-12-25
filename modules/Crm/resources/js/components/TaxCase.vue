<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { onBeforeUnmount, ref, watch } from 'vue';
import CompanyController from '@/actions/Modules/Crm/Http/CompanyController';
import { Button } from '@/components/ui/button';
import { useStrings } from '@/i18n/strings';
import { countryName } from '@/lib/countries';
import { requestJson } from '@/lib/requestJson';
import type { AddressData } from '../types';

/** Which tax the client in the open form will have on an invoice, and why (S-1791). */
type Answer = {
    tax: { case: string | null; reason: string | null; text: string } | null;
    suggestion: { status: string | null; ask: 'vat_id' | 'kind' | null } | null;
};

const props = defineProps<{
    tax: { tax_status: string; country_code: string; vat_id: string | null };
    address: AddressData;
    companyId?: string;
}>();
const emit = defineEmits<{ status: [string]; country: [string] }>();

const { locale } = useStrings();
const answer = ref<Answer | null>(null);
// Only the answer to the last question is shown.
let latest = 0;
let timer: ReturnType<typeof setTimeout> | undefined;

async function ask(): Promise<void> {
    const mine = ++latest;
    const { tax_status, country_code, vat_id } = props.tax;
    const result = await requestJson<Answer>(
        'POST',
        CompanyController.taxCase.url(),
        {
            tax: { tax_status, country_code, vat_id },
            address: {
                postal_code: props.address.postal_code,
                region: props.address.region,
                country_code: props.address.country_code,
            },
            company_id: props.companyId ?? null,
        },
    );

    if (mine === latest) {
        answer.value = result.ok ? result.data : null;
    }
}

watch(
    () => [
        props.tax.tax_status,
        props.tax.country_code,
        props.tax.vat_id,
        props.address.country_code,
        props.address.region,
        props.address.postal_code,
        props.companyId,
    ],
    (_, before) => {
        // What was said before is not about this input.
        latest++;
        clearTimeout(timer);
        timer = setTimeout(ask, before ? 400 : 0);
    },
    { immediate: true },
);
onBeforeUnmount(() => {
    latest++;
    clearTimeout(timer);
});
</script>

<template>
    <div
        v-if="answer?.tax"
        class="space-y-2 rounded-input border px-3 py-2 text-sm"
        :class="{ 'border-warning': answer.tax.case === null }"
        role="status"
        data-test="tax-case"
    >
        <p dir="auto">{{ answer.tax.text }}</p>
        <div
            v-if="answer.suggestion?.status"
            class="flex flex-wrap items-center gap-2"
        >
            <span>{{
                $t('crm:tax_case.suggest', {
                    status: $t(`crm:tax.${answer.suggestion.status}`),
                })
            }}</span>
            <Button
                type="button"
                variant="secondary"
                size="sm"
                data-test="take-tax-status"
                @click="emit('status', answer.suggestion.status)"
                >{{ $t('crm:tax_case.take') }}</Button
            >
        </div>
        <p v-else-if="answer.suggestion?.ask">
            {{
                $t(`crm:tax_case.ask_${answer.suggestion.ask}`, {
                    private: $t('crm:tax.private'),
                    business: $t('crm:tax.non_eu_business'),
                })
            }}
        </p>
        <div
            v-if="address.country_code !== tax.country_code"
            class="flex flex-wrap items-center gap-2"
        >
            <span>{{
                $t('crm:tax_case.address', {
                    country: countryName(address.country_code, locale),
                })
            }}</span>
            <Button
                type="button"
                variant="secondary"
                size="sm"
                data-test="take-tax-country"
                @click="emit('country', address.country_code)"
                >{{ $t('crm:tax_case.take') }}</Button
            >
        </div>
    </div>
</template>
