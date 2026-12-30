<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import {
    ArrowRight,
    Download,
    FileText,
    Mail,
    MoreHorizontal,
} from '@lucide/vue';
import InvoiceTabs from '../components/InvoiceTabs.vue';
import ModuleTabs from '@/components/ModuleTabs.vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import InvoiceDesignController from '@/actions/Modules/Invoices/Http/InvoiceDesignController';
import CatalogController from '@/actions/Modules/Invoices/Http/CatalogController';
import InvoiceController from '@/actions/Modules/Invoices/Http/InvoiceController';
import RecurringInvoiceController from '@/actions/Modules/Invoices/Http/RecurringInvoiceController';
import FormDialog from '@/components/FormDialog.vue';
import EmptyState from '@/components/EmptyState.vue';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import ListFilters from '@/components/ListFilters.vue';
import SavedViews from '@/components/SavedViews.vue';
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
import type { SavedViewsBar } from '@/types/savedViews';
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
    /** A down payment (S-1823). */
    advance?: boolean;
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
    saved: SavedViewsBar;
    invoices: {
        data: Row[];
        prev_page_url: string | null;
        next_page_url: string | null;
    };
    open: boolean;
    /** How many invoices each status tab holds. */
    counts: Record<'all' | 'draft' | 'open' | 'overdue' | 'paid', number>;
    companies: Option[];
    projects: Option[];
    from: string;
    to: string;
    canCreate: boolean;
    /** The dashboard asked for a new invoice. */
    newDialog?: boolean;
    canDesign: boolean;
    /** Whether a row offers to send its invoice. */
    canSend?: boolean;
    /** The reports page, for who may make an invoice from a report. */
    reportsUrl: string | null;
    fromQuotes: boolean;
    /** Whether the company can write down payments (S-1823). */
    downPayments?: boolean;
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
type Kind = '' | 'free' | 'time' | 'quote' | 'advance';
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
// A down payment for a customer, or for a project, which brings its customer (S-1823).
const advance = useForm({
    company_id: props.companies[0]?.value ?? '',
    project_id: '',
    how: 'percent',
    base: '',
    percent: '',
    amount: '',
    reference: '',
});
const advanceErrors = computed(
    () => advance.errors as Record<string, string | undefined>,
);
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
// In the order a person scans them (S-1742): state and due day first, the amounts at the end.
const columns = [
    'status',
    'due_date',
    'number',
    'company',
    'issue_date',
    'net',
    'open',
] as const;

// The status tabs keep the other filters and start at the first page.
const statusTabs = computed(() =>
    (
        [
            ['all', 'invoices:show_all'],
            ['draft', 'invoices:status.draft'],
            ['open', 'invoices:status.open'],
            ['overdue', 'invoices:status.overdue'],
            ['paid', 'invoices:status.paid'],
        ] as const
    ).map(([key, label]) => {
        const rest = { ...props.filters };
        delete rest.status;

        return {
            key,
            test: `status-${key}`,
            text: `${t(label)} (${props.counts[key]})`,
            href: InvoiceController.index({
                query: key === 'all' ? rest : { ...rest, status: key },
            }),
        };
    }),
);

function openNew() {
    kind.value = '';
    quote.clearErrors();
    newOpen.value = true;
}
// From the quick action of the dashboard: the dialog opens at once and the address is cleaned.
if (props.newDialog) {
    openNew();
    router.replace({
        url: InvoiceController.index.url(),
        props: (current) => ({ ...current, newDialog: false }),
        preserveState: true,
        preserveScroll: true,
    });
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
    } else if (kind.value === 'advance') {
        advance
            .transform((d) => ({
                ...(d.project_id
                    ? { project_id: d.project_id }
                    : { company_id: d.company_id }),
                ...(d.how === 'percent'
                    ? { base: d.base, percent: d.percent }
                    : { amount: d.amount }),
                reference: d.reference,
            }))
            .post(InvoiceController.downPayment.url());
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
                about="invoice"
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
                    <Button as-child variant="ghost" class="max-sm:hidden"
                        ><Link
                            :href="CatalogController.index.url()"
                            data-test="catalog-link"
                            >{{ $t('invoices:catalog.link') }}</Link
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
        <ModuleTabs
            :items="statusTabs"
            :current="filters.status ?? 'all'"
            :label="$t('invoices:status_tabs')"
        />
        <SavedViews :saved="saved" :address="filters" />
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
            :description="
                Object.keys(filters).length
                    ? undefined
                    : $t('core:what.invoice.is')
            "
        >
            <Button
                v-if="canCreate && !Object.keys(filters).length"
                data-test="new-invoice-empty"
                @click="openNew"
                >{{ $t('invoices:new') }}</Button
            >
        </EmptyState>
        <div v-else class="relative overflow-x-auto rounded-lg border">
            <table class="w-full text-sm">
                <thead class="bg-muted/50 text-muted-foreground">
                    <tr>
                        <th
                            v-for="c in columns"
                            :key="c"
                            scope="col"
                            class="px-4 py-2 font-medium"
                            :class="
                                c === 'net' || c === 'open'
                                    ? 'text-end'
                                    : 'text-start'
                            "
                        >
                            {{ $t(`invoices:field.${c}`) }}
                        </th>
                        <th scope="col" class="px-4 py-2">
                            <span class="sr-only">{{
                                $t('invoices:row_actions')
                            }}</span>
                        </th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="i in invoices.data" :key="i.id" class="border-t">
                        <td class="px-4 py-2">
                            <Badge
                                :variant="
                                    i.overdue_days
                                        ? 'destructive'
                                        : i.status === 'draft'
                                          ? 'outline'
                                          : 'secondary'
                                "
                                >{{ $t(`invoices:status.${i.status}`) }}</Badge
                            >
                        </td>
                        <td class="px-4 py-2">
                            <bdi>{{ i.due_date && formatDay(i.due_date) }}</bdi>
                            <span
                                v-if="i.overdue_days"
                                class="block text-destructive"
                                >{{
                                    $t('invoices:overdue', {
                                        days: i.overdue_days,
                                    })
                                }}</span
                            >
                        </td>
                        <td class="px-4 py-2">
                            <Link
                                :href="InvoiceController.show(i.id)"
                                class="inline-flex min-h-6 items-center text-link underline-offset-4 hover:underline pointer-coarse:min-h-10"
                                ><bdi>{{
                                    i.number ?? $t('invoices:draft')
                                }}</bdi></Link
                            >
                            <span
                                v-if="i.advance"
                                class="block text-xs text-muted-foreground"
                                data-test="row-advance"
                                >{{ $t('invoices:new_kind.advance') }}</span
                            >
                        </td>
                        <td class="px-4 py-2">
                            <bdi>{{ i.company }}</bdi>
                        </td>
                        <td class="px-4 py-2">
                            <bdi>{{
                                i.issue_date && formatDay(i.issue_date)
                            }}</bdi>
                        </td>
                        <td class="px-4 py-2 text-end tabular-nums">
                            <bdi>{{
                                formatMoney(i.net_minor, i.currency)
                            }}</bdi>
                        </td>
                        <td class="px-4 py-2 text-end tabular-nums">
                            <bdi>{{
                                i.open_minor
                                    ? formatMoney(i.open_minor, i.currency)
                                    : ''
                            }}</bdi>
                        </td>
                        <td class="px-4 py-2 text-end whitespace-nowrap">
                            <!-- Only an issued document has a file and can be sent (S-1742). -->
                            <template v-if="i.number">
                                <Button
                                    v-if="canSend"
                                    as-child
                                    size="icon"
                                    variant="ghost"
                                >
                                    <Link
                                        :href="
                                            InvoiceController.show(i.id, {
                                                query: { send: 1 },
                                            })
                                        "
                                        :data-test="`row-send-${i.id}`"
                                        :aria-label="`${$t('invoices:send.title')}: ${i.number}`"
                                        ><Mail aria-hidden="true"
                                    /></Link>
                                </Button>
                                <Button as-child size="icon" variant="ghost">
                                    <a
                                        :href="InvoiceController.pdf.url(i.id)"
                                        download
                                        :data-test="`row-pdf-${i.id}`"
                                        :aria-label="`PDF: ${i.number}`"
                                        ><Download aria-hidden="true"
                                    /></a>
                                </Button>
                            </template>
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
        :processing="
            free.processing ||
            time.processing ||
            quote.processing ||
            advance.processing
        "
        @submit="create"
    >
        <div
            class="grid grid-cols-2 gap-2 sm:col-span-2 sm:grid-cols-3"
            role="group"
            :aria-label="$t('invoices:new_kind.label')"
        >
            <Button
                type="button"
                class="h-auto min-h-11 whitespace-normal"
                :variant="kind === 'free' ? 'secondary' : 'outline'"
                :aria-pressed="kind === 'free'"
                data-test="kind-free"
                @click="choose('free')"
                >{{ $t('invoices:new_kind.free') }}</Button
            >
            <Button
                type="button"
                class="h-auto min-h-11 whitespace-normal"
                :variant="kind === 'time' ? 'secondary' : 'outline'"
                :aria-pressed="kind === 'time'"
                data-test="kind-time"
                @click="choose('time')"
                >{{ $t('invoices:new_kind.time') }}</Button
            >
            <Button
                v-if="fromQuotes"
                type="button"
                class="h-auto min-h-11 whitespace-normal"
                :variant="kind === 'quote' ? 'secondary' : 'outline'"
                :aria-pressed="kind === 'quote'"
                data-test="kind-quote"
                @click="choose('quote')"
                >{{ $t('invoices:new_kind.quote') }}</Button
            >
            <Button
                v-if="downPayments"
                type="button"
                class="h-auto min-h-11 whitespace-normal"
                :variant="kind === 'advance' ? 'secondary' : 'outline'"
                :aria-pressed="kind === 'advance'"
                data-test="kind-advance"
                @click="choose('advance')"
                >{{ $t('invoices:new_kind.advance') }}</Button
            >
            <Button
                v-if="reportsUrl"
                as-child
                variant="outline"
                class="h-auto min-h-11 whitespace-normal"
                ><Link :href="reportsUrl ?? ''" data-test="kind-report"
                    >{{ $t('invoices:new_kind.report') }} <ArrowRight /></Link
            ></Button>
            <Button
                as-child
                variant="outline"
                class="h-auto min-h-11 whitespace-normal"
                ><Link
                    :href="RecurringInvoiceController.index()"
                    data-test="kind-recurring"
                    >{{ $t('invoices:new_kind.recurring') }}
                    <ArrowRight /></Link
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
        <template v-else-if="kind === 'advance'">
            <p class="text-sm text-muted-foreground sm:col-span-2">
                {{ $t('invoices:down_payment.help') }}
            </p>
            <SelectField
                v-if="projects.length"
                v-model="advance.project_id"
                name="project_id"
                :label="$t('invoices:field.project')"
                :errors="advanceErrors"
                :options="[
                    { value: '', text: $t('invoices:down_payment.no_project') },
                    ...projects,
                ]"
            />
            <SelectField
                v-if="!advance.project_id"
                v-model="advance.company_id"
                name="company_id"
                :label="$t('invoices:field.company')"
                :errors="advanceErrors"
                :options="companies"
            />
            <SelectField
                v-model="advance.how"
                class="sm:col-span-2"
                name="how"
                :label="$t('invoices:down_payment.how')"
                :errors="advanceErrors"
                :options="
                    ['percent', 'amount'].map((value) => ({
                        value,
                        text: $t(`invoices:down_payment.by_${value}`),
                    }))
                "
            />
            <template v-if="advance.how === 'percent'">
                <TextField
                    v-model="advance.base"
                    name="base"
                    inputmode="decimal"
                    :label="$t('invoices:down_payment.base')"
                    :errors="advanceErrors"
                    required
                />
                <TextField
                    v-model="advance.percent"
                    name="percent"
                    inputmode="decimal"
                    :label="$t('invoices:down_payment.percent')"
                    :errors="advanceErrors"
                    required
                />
            </template>
            <TextField
                v-else
                v-model="advance.amount"
                name="amount"
                inputmode="decimal"
                :label="$t('invoices:down_payment.amount')"
                :errors="advanceErrors"
                required
            />
            <TextField
                v-model="advance.reference"
                class="sm:col-span-2"
                name="reference"
                :maxlength="120"
                :label="$t('invoices:down_payment.reference')"
                :errors="advanceErrors"
            />
            <InputError
                class="sm:col-span-2"
                :message="advanceErrors.down_payment"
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
