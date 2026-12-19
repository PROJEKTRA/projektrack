<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { FileText, MoreHorizontal } from '@lucide/vue';
import InvoiceTabs from '../components/InvoiceTabs.vue';
import { Head, Link, useForm } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import InvoiceDesignController from '@/actions/Modules/Invoices/Http/InvoiceDesignController';
import InvoiceController from '@/actions/Modules/Invoices/Http/InvoiceController';
import FormDialog from '@/components/FormDialog.vue';
import EmptyState from '@/components/EmptyState.vue';
import Heading from '@/components/Heading.vue';
import ListFilters from '@/components/ListFilters.vue';
import SelectField from '@/components/SelectField.vue';
import TextField from '@/components/TextField.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { formatDay, formatMoney } from '@/i18n/formats';
import { t } from '@/i18n/strings';
import LinesEditor from '../components/LinesEditor.vue';
import type { Line } from '../components/LinesEditor.vue';

type Row = {
    id: string;
    number: string | null;
    company: string;
    status: string;
    issue_date: string | null;
    due_date: string | null;
    net_minor: number;
    gross_minor: number;
    open_minor: number;
    overdue_days: number;
    currency: string;
};
type Option = { value: string; text: string };

const props = defineProps<{
    /** What the list is filtered by. */
    filters: Record<string, string>;
    invoices: {
        data: Row[];
        prev_page_url: string | null;
        next_page_url: string | null;
    };
    open: boolean;
    companies: Option[];
    projects: Option[];
    from: string;
    to: string;
    canCreate: boolean;
    canDesign: boolean;
}>();

defineOptions({
    layout: () => ({
        breadcrumbs: [
            { title: t('invoices:title'), href: InvoiceController.index() },
        ],
    }),
});

const freeOpen = ref(false);
const timeOpen = ref(false);
const free = useForm({
    company_id: props.companies[0]?.value ?? '',
    service_from: props.from,
    service_to: props.to,
    lines: [] as Line[],
});
const time = useForm({
    project_id: props.projects[0]?.value ?? '',
    period_from: props.from,
    period_to: props.to,
});
const freeErrors = computed(
    () => free.errors as Record<string, string | undefined>,
);
const timeErrors = computed(
    () => time.errors as Record<string, string | undefined>,
);
</script>

<template>
    <Head :title="$t('invoices:title')" />

    <div class="space-y-6 px-4 py-6">
        <div
            class="flex flex-wrap items-start justify-between gap-4 [&>header]:mb-0"
        >
            <Heading
                :title="$t('invoices:title')"
                :description="$t('invoices:description')"
            />
            <div
                class="flex w-full flex-wrap items-center gap-2 sm:ms-auto sm:w-auto sm:justify-end"
            >
                <Button
                    v-if="canDesign"
                    as-child
                    variant="ghost"
                    class="max-sm:hidden"
                    ><Link
                        :href="InvoiceDesignController.edit()"
                        data-test="invoice-design"
                        >{{ $t('invoices:design.open') }}</Link
                    ></Button
                >
                <template v-if="canCreate">
                    <!-- BL-071: the chosen design with the own data, before the first invoice. -->
                    <Button as-child variant="ghost" class="max-sm:hidden"
                        ><a
                            :href="InvoiceController.sample.url()"
                            target="_blank"
                            data-test="design-sample"
                            >{{ $t('invoices:settings.design_sample') }}</a
                        ></Button
                    >
                    <Button
                        variant="secondary"
                        data-test="new-invoice"
                        @click="freeOpen = true"
                        >{{ $t('invoices:new') }}</Button
                    >
                    <Button
                        data-test="new-time-invoice"
                        @click="timeOpen = true"
                        >{{ $t('invoices:new_time') }}</Button
                    >
                </template>
                <!-- On a phone the two quiet links wait in a menu, so the row keeps its main actions. -->
                <DropdownMenu v-if="canDesign || canCreate">
                    <DropdownMenuTrigger as-child>
                        <Button
                            variant="ghost"
                            class="sm:hidden"
                            data-test="invoice-more"
                            ><MoreHorizontal />{{
                                $t('core:common.more')
                            }}</Button
                        >
                    </DropdownMenuTrigger>
                    <DropdownMenuContent align="start">
                        <DropdownMenuItem v-if="canDesign" as-child>
                            <Link
                                :href="InvoiceDesignController.edit()"
                                data-test="invoice-design-menu"
                                >{{ $t('invoices:design.open') }}</Link
                            >
                        </DropdownMenuItem>
                        <DropdownMenuItem v-if="canCreate" as-child>
                            <a
                                :href="InvoiceController.sample.url()"
                                target="_blank"
                                data-test="design-sample-menu"
                                >{{ $t('invoices:settings.design_sample') }}</a
                            >
                        </DropdownMenuItem>
                    </DropdownMenuContent>
                </DropdownMenu>
            </div>
        </div>
        <InvoiceTabs current="all" />
        <div class="flex flex-wrap gap-2">
            <Button as-child :variant="open ? 'outline' : 'secondary'"
                ><Link :href="InvoiceController.index()">{{
                    $t('invoices:show_all')
                }}</Link></Button
            >
            <Button as-child :variant="open ? 'secondary' : 'outline'"
                ><Link
                    :href="InvoiceController.index({ query: { show: 'open' } })"
                    >{{ $t('invoices:show_open') }}</Link
                ></Button
            >
        </div>
        <ListFilters
            :empty="invoices.data.length === 0"
            :url="InvoiceController.index.url()"
            :export-url="InvoiceController.exportMethod.url()"
            :filters="filters"
            :companies="companies"
            :statuses="
                [
                    'draft',
                    'finalized',
                    'cancelled',
                    'open',
                    'overdue',
                    'paid',
                ].map((value) => ({
                    value,
                    text: $t(`invoices:status.${value}`),
                }))
            "
            :sorts="[
                { value: '', text: $t('invoices:field.number') },
                { value: 'net', text: $t('invoices:field.net') },
                { value: 'due_date', text: $t('invoices:field.due_date') },
            ]"
        />
        <EmptyState
            v-if="invoices.data.length === 0"
            :icon="FileText"
            :title="
                Object.keys(filters).length
                    ? $t('core:list.no_match')
                    : $t('invoices:empty')
            "
        />
        <div v-else class="relative overflow-x-auto rounded-lg border">
            <table class="w-full text-sm">
                <thead class="bg-muted/50 text-muted-foreground">
                    <tr>
                        <th
                            v-for="c in [
                                'number',
                                'company',
                                'status',
                                'issue_date',
                                'due_date',
                                'gross',
                                'open',
                            ]"
                            :key="c"
                            scope="col"
                            class="px-4 py-2 text-start font-medium"
                        >
                            {{ $t(`invoices:field.${c}`) }}
                        </th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="i in invoices.data" :key="i.id" class="border-t">
                        <td class="px-4 py-2">
                            <Link
                                :href="InvoiceController.show(i.id)"
                                class="inline-flex min-h-6 items-center text-primary underline-offset-4 hover:underline pointer-coarse:min-h-10"
                                ><bdi>{{
                                    i.number ?? $t('invoices:draft')
                                }}</bdi></Link
                            >
                        </td>
                        <td class="px-4 py-2">
                            <bdi>{{ i.company }}</bdi>
                        </td>
                        <td class="px-4 py-2">
                            <Badge variant="secondary">{{
                                $t(`invoices:status.${i.status}`)
                            }}</Badge>
                        </td>
                        <td class="px-4 py-2">
                            <bdi>{{
                                i.issue_date && formatDay(i.issue_date)
                            }}</bdi>
                        </td>
                        <td class="px-4 py-2">
                            <bdi>{{ i.due_date && formatDay(i.due_date) }}</bdi>
                            <span
                                v-if="i.overdue_days"
                                class="text-destructive"
                                >{{
                                    $t('invoices:overdue', {
                                        days: i.overdue_days,
                                    })
                                }}</span
                            >
                        </td>
                        <td class="px-4 py-2 tabular-nums">
                            <bdi>{{
                                formatMoney(
                                    i.status === 'draft'
                                        ? i.net_minor
                                        : i.gross_minor,
                                    i.currency,
                                )
                            }}</bdi>
                        </td>
                        <td class="px-4 py-2 tabular-nums">
                            <bdi>{{
                                i.open_minor
                                    ? formatMoney(i.open_minor, i.currency)
                                    : ''
                            }}</bdi>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
        <div
            v-if="invoices.prev_page_url || invoices.next_page_url"
            class="flex gap-2"
        >
            <Button v-if="invoices.prev_page_url" as-child variant="secondary"
                ><Link :href="invoices.prev_page_url">{{
                    $t('invoices:previous')
                }}</Link></Button
            >
            <Button v-if="invoices.next_page_url" as-child variant="secondary"
                ><Link :href="invoices.next_page_url">{{
                    $t('invoices:next')
                }}</Link></Button
            >
        </div>
    </div>

    <FormDialog
        v-model:open="freeOpen"
        :title="$t('invoices:new')"
        :save="$t('invoices:create')"
        :processing="free.processing"
        @submit="free.post(InvoiceController.store.url())"
    >
        <SelectField
            v-model="free.company_id"
            name="company_id"
            :label="$t('invoices:field.company')"
            :errors="freeErrors"
            :options="companies"
        />
        <span />
        <TextField
            v-model="free.service_from"
            name="service_from"
            type="date"
            :label="$t('invoices:field.from')"
            :errors="freeErrors"
            required
        />
        <TextField
            v-model="free.service_to"
            name="service_to"
            type="date"
            :label="$t('invoices:field.to')"
            :errors="freeErrors"
            required
        />
        <LinesEditor v-model="free.lines" :errors="freeErrors" />
    </FormDialog>
    <FormDialog
        v-model:open="timeOpen"
        :title="$t('invoices:new_time')"
        :save="$t('invoices:create')"
        :processing="time.processing"
        @submit="time.post(InvoiceController.fromTime.url())"
    >
        <SelectField
            v-model="time.project_id"
            name="project_id"
            :label="$t('invoices:field.project')"
            :errors="timeErrors"
            :options="projects"
        />
        <span />
        <TextField
            v-model="time.period_from"
            name="period_from"
            type="date"
            :label="$t('invoices:field.from')"
            :errors="timeErrors"
            required
        />
        <TextField
            v-model="time.period_to"
            name="period_to"
            type="date"
            :label="$t('invoices:field.to')"
            :errors="timeErrors"
            required
        />
    </FormDialog>
</template>
