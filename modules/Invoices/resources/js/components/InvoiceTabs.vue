<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import AccountingController from '@/actions/Modules/Invoices/Http/AccountingController';
import InvoiceController from '@/actions/Modules/Invoices/Http/InvoiceController';
import RecurringInvoiceController from '@/actions/Modules/Invoices/Http/RecurringInvoiceController';
import SalesTaxController from '@/actions/Modules/Invoices/Http/SalesTaxController';
import ModuleTabs from '@/components/ModuleTabs.vue';
import { t } from '@/i18n/strings';

const props = defineProps<{ current: string }>();

const page = usePage<{ country?: string | null }>();
const items = computed(() => [
    {
        key: 'all',
        text: t('invoices:title'),
        href: InvoiceController.index(),
    },
    {
        key: 'recurring',
        text: t('invoices:recurring.title'),
        href: RecurringInvoiceController.index(),
    },
    {
        key: 'accounting',
        test: 'accounting',
        text: t('invoices:accounting.title'),
        href: AccountingController.index(),
    },
    ...(page.props.country === 'US' || props.current === 'sales_tax'
        ? [
              {
                  key: 'sales_tax',
                  text: t('invoices:sales_tax.title'),
                  href: SalesTaxController.index(),
              },
          ]
        : []),
]);
</script>

<template>
    <ModuleTabs
        :items="items"
        :current="current"
        :label="$t('invoices:title')"
    />
</template>
