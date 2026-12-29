<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { Head, router, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import AccountingController from '@/actions/Modules/Invoices/Http/AccountingController';
import Heading from '@/components/Heading.vue';
import SelectField from '@/components/SelectField.vue';
import TextField from '@/components/TextField.vue';
import { Button } from '@/components/ui/button';
import { formatMoney } from '@/i18n/formats';
import { t } from '@/i18n/strings';
import InvoiceTabs from '../components/InvoiceTabs.vue';

const props = defineProps<{
    from: string;
    to: string;
    fileTypes: string[];
    companies: { value: string; text: string }[];
    /** Only for companies in the United States. */
    salesTax:
        | {
              state: string;
              name: string;
              level: string;
              net_minor: number;
              tax_minor: number;
          }[]
        | null;
    currency: string;
}>();

defineOptions({
    layout: () => ({
        breadcrumbs: [
            {
                title: t('invoices:accounting.title'),
                href: AccountingController.index(),
            },
        ],
    }),
});

const from = ref(props.from);
const to = ref(props.to);
const company = ref(props.companies[0]?.value ?? '');
const period = computed(() => ({ from: from.value, to: to.value }));
// Links are no form: without both days they lead nowhere.
const errors = computed(() => usePage().props.errors ?? {});
const whole = computed(() => from.value !== '' && to.value !== '');

function show(): void {
    router.get(AccountingController.index.url(), period.value, {
        preserveState: true,
    });
}
</script>

<template>
    <Head :title="$t('invoices:accounting.title')" />

    <div class="space-y-8 px-4 py-6">
        <Heading
            :title="$t('invoices:accounting.title')"
            :description="$t('invoices:accounting.description')"
        />
        <InvoiceTabs current="accounting" />
        <form
            class="grid gap-4 sm:flex sm:flex-wrap sm:items-end"
            @submit.prevent="show"
        >
            <TextField
                v-model="from"
                name="from"
                type="date"
                :label="$t('invoices:field.from')"
                :errors="errors"
                required
            />
            <TextField
                v-model="to"
                name="to"
                type="date"
                :label="$t('invoices:field.to')"
                :errors="errors"
                required
            />
            <Button v-if="salesTax" type="submit" variant="secondary">{{
                $t('invoices:accounting.show')
            }}</Button>
        </form>

        <section class="space-y-2 rounded-card border bg-card p-4">
            <h2 class="font-medium">
                {{ $t('invoices:accounting.export') }}
            </h2>
            <p class="text-sm text-muted-foreground">
                {{ $t('invoices:accounting.export_help') }}
            </p>
            <div
                role="group"
                :aria-label="$t('invoices:accounting.export')"
                class="inline-flex gap-px overflow-hidden rounded-button bg-border"
            >
                <Button
                    v-for="format in fileTypes"
                    :key="format"
                    as-child
                    variant="secondary"
                    class="rounded-none"
                    ><a
                        :href="
                            whole
                                ? AccountingController.export.url({
                                      query: { ...period, format },
                                  })
                                : undefined
                        "
                        :aria-disabled="!whole"
                        :class="!whole && 'opacity-50'"
                        :data-test="`export-${format}`"
                        ><bdi>{{ format.toUpperCase() }}</bdi></a
                    ></Button
                >
            </div>
        </section>

        <section v-if="companies.length" class="space-y-2">
            <h2 class="font-medium">{{ $t('invoices:statement.title') }}</h2>
            <div
                class="grid justify-items-start gap-4 sm:flex sm:flex-wrap sm:items-end"
            >
                <SelectField
                    v-model="company"
                    class="w-full sm:w-auto"
                    name="company_id"
                    :label="$t('invoices:field.company')"
                    :errors="{}"
                    :options="companies"
                />
                <Button as-child variant="secondary"
                    ><a
                        :href="
                            whole
                                ? AccountingController.statement.url({
                                      query: { ...period, company_id: company },
                                  })
                                : undefined
                        "
                        :aria-disabled="!whole"
                        :class="!whole && 'opacity-50'"
                        data-test="statement"
                        >{{ $t('invoices:pdf') }}</a
                    ></Button
                >
            </div>
        </section>

        <section
            v-if="salesTax && from === props.from && to === props.to"
            class="space-y-2"
        >
            <h2 class="font-medium">{{ $t('invoices:sales_tax.report') }}</h2>
            <p v-if="salesTax.length === 0" class="text-muted-foreground">
                {{ $t('invoices:sales_tax.report_empty') }}
            </p>
            <div v-else class="relative overflow-x-auto rounded-lg border">
                <table class="w-full text-sm">
                    <thead class="bg-muted/50 text-muted-foreground">
                        <tr>
                            <th
                                v-for="c in ['state', 'level', 'name']"
                                :key="c"
                                scope="col"
                                class="px-3 py-2 text-start font-medium"
                            >
                                {{ $t(`invoices:sales_tax.field.${c}`) }}
                            </th>
                            <th
                                v-for="c in ['taxable', 'tax']"
                                :key="c"
                                scope="col"
                                class="px-3 py-2 text-end font-medium"
                            >
                                {{ $t(`invoices:sales_tax.field.${c}`) }}
                            </th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr
                            v-for="(r, i) in salesTax"
                            :key="i"
                            class="border-t"
                        >
                            <td class="px-3 py-2">
                                <bdi>{{ r.state }}</bdi>
                            </td>
                            <td class="px-3 py-2">
                                {{ $t(`invoices:sales_tax.level.${r.level}`) }}
                            </td>
                            <td class="px-3 py-2">
                                <bdi>{{ r.name }}</bdi>
                            </td>
                            <td class="px-3 py-2 text-end tabular-nums">
                                <bdi>{{
                                    formatMoney(r.net_minor, currency)
                                }}</bdi>
                            </td>
                            <td class="px-3 py-2 text-end tabular-nums">
                                <bdi>{{
                                    formatMoney(r.tax_minor, currency)
                                }}</bdi>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>
    </div>
</template>
