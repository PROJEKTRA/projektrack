<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { Link, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import AccountingController from '@/actions/Modules/Invoices/Http/AccountingController';
import InvoiceController from '@/actions/Modules/Invoices/Http/InvoiceController';
import RecurringInvoiceController from '@/actions/Modules/Invoices/Http/RecurringInvoiceController';
import SalesTaxController from '@/actions/Modules/Invoices/Http/SalesTaxController';
import { Button } from '@/components/ui/button';
import { t } from '@/i18n/strings';

defineProps<{ current: string }>();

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
        text: t('invoices:accounting.title'),
        href: AccountingController.index(),
    },
    ...(page.props.country === 'US'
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
    <nav class="flex flex-wrap gap-2" :aria-label="$t('invoices:title')">
        <Button
            v-for="item in items"
            :key="item.key"
            as-child
            size="sm"
            :variant="item.key === current ? 'secondary' : 'ghost'"
            ><Link
                :href="item.href"
                :aria-current="item.key === current ? 'page' : undefined"
                :data-test="`tab-${item.key}`"
                >{{ item.text }}</Link
            ></Button
        >
    </nav>
</template>
