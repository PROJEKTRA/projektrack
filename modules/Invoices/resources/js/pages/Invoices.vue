<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { ArrowRight, FileText, MoreHorizontal } from '@lucide/vue';
import InvoiceTabs from '../components/InvoiceTabs.vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import InvoiceDesignController from '@/actions/Modules/Invoices/Http/InvoiceDesignController';
import InvoiceController from '@/actions/Modules/Invoices/Http/InvoiceController';
import RecurringInvoiceController from '@/actions/Modules/Invoices/Http/RecurringInvoiceController';
import FormDialog from '@/components/FormDialog.vue';
import EmptyState from '@/components/EmptyState.vue';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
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
/** An accepted quote that waits for its invoice (S-1718). */
type QuoteRow = {
    id: string;
    number: string;
    company: string;
    title: string;
    net_minor: number;
    currency: string;
    url: string;
};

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
    /** The reports page, for who may make an invoice from a report. */
    reportsUrl: string | null;
    fromQuotes: boolean;
    /** Loaded when "From a quote" is chosen. */
    quotes?: QuoteRow[];
    today: string;
}>();

defineOptions({
    layout: () => ({
        breadcrumbs: [
            { title: t('invoices:title'), href: InvoiceController.index() },
        ],
    }),
});

// One button, the kind is chosen in the dialog (S-1717).
type Kind = '' | 'free' | 'time' | 'quote';
const newOpen = ref(false);
const kind = ref<Kind>('');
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
const quote = useForm({
    id: '',
    service_from: props.today,
    service_to: props.today,
});
const quoteErrors = computed(
    () => quote.errors as Record<string, string | undefined>,
);
const quoteOptions = computed(() =>
    (props.quotes ?? []).map((q) => ({
        value: q.id,
        text: [
            q.number,
            q.company,
            q.title,
            formatMoney(q.net_minor, q.currency),
        ].join(' · '),
    })),
);
// The newest one is offered first, as the first project is for an invoice from time.
watch(
    () => props.quotes,
    (rows) => {
        if (rows && !rows.some((q) => q.id === quote.id)) {
            quote.id = rows[0]?.id ?? '';
        }
    },
);
// Nothing to create until a kind is chosen, and from a quote only when one can be chosen.
const ready = computed(
    () =>
        kind.value !== '' &&
        (kind.value !== 'quote' || (props.quotes?.length ?? 0) > 0),
);
function openNew() {
    kind.value = '';
    quote.clearErrors();
    newOpen.value = true;
}
function choose(chosen: Kind) {
    kind.value = chosen;
    if (chosen === 'quote') {
        router.reload({ only: ['quotes'] });
    }
}
function create() {
    if (kind.value === 'free') {
        free.post(InvoiceController.store.url());
    } else if (kind.value === 'time') {
        time.post(InvoiceController.fromTime.url());
    } else if (kind.value === 'quote') {
        const row = props.quotes?.find((q) => q.id === quote.id);
        if (row) {
            // The quote's own route makes the draft; a refusal means the list changed.
            quote
                .transform(({ service_from, service_to }) => ({
                    service_from,
                    service_to,
                }))
                .post(row.url, {
                    onError: () => router.reload({ only: ['quotes'] }),
                });
        }
    }
}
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
                    <Button data-test="new-invoice" @click="openNew">{{
                        $t('invoices:new')
                    }}</Button>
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
        v-model:open="newOpen"
        :title="$t('invoices:new')"
        :description="$t('invoices:new_hint')"
        :save="ready ? $t('invoices:create') : ''"
        :processing="free.processing || time.processing || quote.processing"
        @submit="create"
    >
        <div
            class="grid grid-cols-2 gap-2 sm:col-span-2 sm:grid-cols-3"
            role="group"
            :aria-label="$t('invoices:new_kind.label')"
        >
            <Button
                type="button"
                class="min-h-11"
                :variant="kind === 'free' ? 'secondary' : 'outline'"
                :aria-pressed="kind === 'free'"
                data-test="kind-free"
                @click="choose('free')"
                >{{ $t('invoices:new_kind.free') }}</Button
            >
            <Button
                type="button"
                class="min-h-11"
                :variant="kind === 'time' ? 'secondary' : 'outline'"
                :aria-pressed="kind === 'time'"
                data-test="kind-time"
                @click="choose('time')"
                >{{ $t('invoices:new_kind.time') }}</Button
            >
            <Button
                v-if="fromQuotes"
                type="button"
                class="min-h-11"
                :variant="kind === 'quote' ? 'secondary' : 'outline'"
                :aria-pressed="kind === 'quote'"
                data-test="kind-quote"
                @click="choose('quote')"
                >{{ $t('invoices:new_kind.quote') }}</Button
            >
            <Button
                v-if="reportsUrl"
                as-child
                variant="outline"
                class="min-h-11"
                ><Link :href="reportsUrl ?? ''" data-test="kind-report"
                    >{{ $t('invoices:new_kind.report') }}
                    <ArrowRight class="rtl:rotate-180" /></Link
            ></Button>
            <Button as-child variant="outline" class="min-h-11"
                ><Link
                    :href="RecurringInvoiceController.index()"
                    data-test="kind-recurring"
                    >{{ $t('invoices:new_kind.recurring') }}
                    <ArrowRight class="rtl:rotate-180" /></Link
            ></Button>
        </div>
        <template v-if="kind === 'free'">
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
        </template>
        <template v-else-if="kind === 'time'">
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
        </template>
        <template v-else-if="kind === 'quote'">
            <p
                v-if="quotes === undefined"
                class="text-sm text-muted-foreground sm:col-span-2"
            >
                {{ $t('core:common.loading') }}
            </p>
            <p
                v-else-if="quotes.length === 0"
                class="text-sm text-muted-foreground sm:col-span-2"
                data-test="no-quotes"
            >
                {{ $t('invoices:no_quotes') }}
            </p>
            <template v-else>
                <SelectField
                    v-model="quote.id"
                    class="sm:col-span-2"
                    name="quote_id"
                    :label="$t('invoices:field.quote')"
                    :errors="quoteErrors"
                    :options="quoteOptions"
                    @change="quote.clearErrors()"
                />
                <TextField
                    v-model="quote.service_from"
                    name="service_from"
                    type="date"
                    :label="$t('invoices:field.from')"
                    :errors="quoteErrors"
                    required
                />
                <TextField
                    v-model="quote.service_to"
                    name="service_to"
                    type="date"
                    :label="$t('invoices:field.to')"
                    :errors="quoteErrors"
                    required
                />
            </template>
            <InputError class="sm:col-span-2" :message="quoteErrors.quote" />
        </template>
    </FormDialog>
</template>
