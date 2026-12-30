<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { Head, Link, useForm, usePage } from '@inertiajs/vue3';
import { FileText, Mail, Plus } from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import ReportController from '@/actions/Modules/ServiceReports/Http/ReportController';
import PdfPreview from '@/components/PdfPreview.vue';
import BarList from '@/components/BarList.vue';
import ChoiceFilters from '@/components/ChoiceFilters.vue';
import EmptyState from '@/components/EmptyState.vue';
import FormDialog from '@/components/FormDialog.vue';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import SavedViews from '@/components/SavedViews.vue';
import SelectField from '@/components/SelectField.vue';
import TextField from '@/components/TextField.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { formatDay } from '@/i18n/formats';
import { t } from '@/i18n/strings';
import { hoursMinutes } from '@/lib/chart';
import { monthChoices } from '@/lib/months';
import type { Address, SavedViewsBar } from '@/types/savedViews';
import SendReports from '../components/SendReports.vue';
import SentTo from '../components/SentTo.vue';
import type { Sent } from '../components/SentTo.vue';
import { usualLook } from '../look';
import type { Look } from '../look';
import ReportLook from '../components/ReportLook.vue';

// Minutes per person and per work package of one report, read from its frozen content.
type Figures = {
    minutes: number;
    people: { label: string; minutes: number }[];
    packages: { label: string; minutes: number }[];
};
const figuresOpen = ref(false);
const figuresTitle = ref('');
const figures = ref<Figures | null>(null);
const figuresFailed = ref(false);

async function showFigures(id: string, label: string): Promise<void> {
    figures.value = null;
    figuresFailed.value = false;
    figuresTitle.value = label;
    figuresOpen.value = true;

    try {
        const response = await fetch(ReportController.figures.url(id), {
            credentials: 'same-origin',
            headers: {
                Accept: 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
            },
        });

        if (!response.ok) {
            throw new Error(String(response.status));
        }

        figures.value = (await response.json()) as Figures;
    } catch {
        figuresFailed.value = true;
    }
}

const asBars = (rows: { label: string; minutes: number }[]) =>
    rows.map((r) => ({ label: r.label, value: r.minutes }));

const props = defineProps<{
    reports: {
        id: string;
        number: string;
        version: number;
        status: 'draft' | 'approved' | 'outdated';
        project: string;
        from: string;
        to: string;
        with_amounts: boolean;
        may_approve: boolean;
        // Projects with time that its author may not report on (S-1827).
        left_out: number;
        // On a person, for the inside only.
        inside: boolean;
        may_version: boolean;
        // Number and version, for example "SR-2026-0012 v2".
        label: string;
        // The work package, contract or person of the report; null for the whole project (S-0953).
        scope: string | null;
        // The draft or invoice of this version (S-0961).
        invoice: string | null;
        may_invoice: boolean;
        // By mail (S-1837); empty for who may not send it.
        sent: Sent[];
        // Links that redirect to a fresh signed link (S-0954).
        downloads: Record<'pdf' | 'docx' | 'xlsx' | 'csv', string>;
    }[];
    // What the list is narrowed to, and what it can be narrowed to (S-1852).
    filters: Address;
    choices: { companies: Choice[]; projects: Choice[] };
    saved: SavedViewsBar;
    today: string;
    // Where "Create invoice" is sent; null without the right to create invoices.
    invoiceUrl: string | null;
    maySend: boolean;
    // What each project offers to report on (S-0953).
    projects: {
        value: string;
        text: string;
        company_id: string;
        amounts: boolean;
        packages: Choice[];
        contracts: Choice[];
        people: Choice[];
    }[];
    // The own DOCX templates (S-1850), for who may set them.
    templatesUrl: string | null;
    // Over several projects (S-1827).
    companies: Choice[];
    people: Choice[];
    // The look each customer has kept (S-1840), and the languages of documents.
    looks: Record<string, Look>;
    languages: Choice[];
    from: string;
    to: string;
    // The last complete week, month and quarter, in the time zone of the tenant.
    periods: Record<Period, { from: string; to: string }>;
}>();

type Choice = { value: string; text: string };
type Period = 'week' | 'month' | 'quarter';

const filtered = computed(() => Object.keys(props.filters).length > 0);
const filterFields = computed(() => {
    const all = { value: '', text: t('core:list.all') };

    return [
        {
            name: 'status',
            label: t('core:list.status'),
            options: [
                all,
                ...['draft', 'approved', 'outdated'].map((value) => ({
                    value,
                    text: t(`service_reports:status.${value}`),
                })),
            ],
        },
        {
            name: 'company_id',
            label: t('core:list.customer'),
            options: [all, ...props.choices.companies],
        },
        {
            name: 'project_id',
            label: t('service_reports:field.project'),
            options: [all, ...props.choices.projects],
        },
        {
            name: 'month',
            label: t('core:list.month'),
            options: monthChoices(
                props.today,
                { text: t('core:list.all_months'), isThisMonth: false },
                String(props.filters.month ?? ''),
            ),
        },
    ];
});

defineOptions({
    layout: () => ({
        breadcrumbs: [
            {
                title: t('service_reports:title'),
                href: ReportController.index(),
            },
        ],
    }),
});

const open = ref(false);
const form = useForm({
    project_id: props.projects[0]?.value ?? '',
    period_from: props.from,
    period_to: props.to,
    // On by default, so an approved report can become an invoice (BL-071); sent only
    // where the person may see amounts (submit).
    with_amounts: true,
    scope: 'project' as string,
    scope_id: '',
    look: usualLook(),
    keep_look: false,
});
const errors = computed(
    () => form.errors as Record<string, string | undefined>,
);
const project = computed(() =>
    props.projects.find((p) => p.value === form.project_id),
);
// A customer or a person over several projects (S-1827): the server asks the right in each.
const wide = computed(() => ['company', 'person'].includes(form.scope));
const mayAmounts = computed(() =>
    wide.value
        ? props.projects.some((p) => p.amounts)
        : (project.value?.amounts ?? false),
);

// Presets (S-0953): the whole project, or one work package, contract or person of it.
const presets = computed(() =>
    ['project', 'work_package', 'contract', 'user', 'company', 'person'].map(
        (value) => ({
            value,
            text: t(`service_reports:preset.${value}`),
        }),
    ),
);
const items = computed((): Choice[] => {
    if (wide.value) {
        return form.scope === 'company' ? props.companies : props.people;
    }

    const p = project.value;
    if (p === undefined) {
        return [];
    }

    return form.scope === 'work_package'
        ? p.packages
        : form.scope === 'contract'
          ? p.contracts
          : form.scope === 'user'
            ? p.people
            : [];
});

// Another project or preset starts with its first choice.
watch(
    () => [form.project_id, form.scope],
    () => (form.scope_id = items.value[0]?.value ?? ''),
);

// The customer of the report; none for one on a person.
const company = computed(() =>
    form.scope === 'person'
        ? ''
        : form.scope === 'company'
          ? form.scope_id
          : (project.value?.company_id ?? ''),
);
const companyName = computed(
    () => props.companies.find((c) => c.value === company.value)?.text ?? '',
);

// Each customer starts with the look kept for it (S-1840).
watch(
    [company, () => props.looks],
    () => {
        form.look = usualLook(props.looks[company.value]);
        form.keep_look = false;
    },
    { immediate: true },
);

// Periods: the last complete week, month or quarter; changed dates are a custom period.
const period = ref<string>('month');
const periodChoices = computed(() =>
    ['week', 'month', 'quarter', 'custom'].map((value) => ({
        value,
        text: t(`service_reports:period.${value}`),
    })),
);

watch(period, (chosen) => {
    const dates = props.periods[chosen as Period] as
        { from: string; to: string } | undefined;
    if (dates !== undefined) {
        form.period_from = dates.from;
        form.period_to = dates.to;
    }
});

function customPeriod(): void {
    period.value = 'custom';
}

// Approval and new versions (S-0957); a refusal is shown above the list.
const action = useForm({});

function approve(id: string): void {
    action.post(ReportController.approve.url(id), { preserveScroll: true });
}

function newVersion(id: string): void {
    action.post(ReportController.version.url(id), { preserveScroll: true });
}

// All reports of a period at once (PRD-REP-07).
const sendOpen = ref(false);
const batchOpen = ref(false);
const batch = useForm({
    period_from: props.from,
    period_to: props.to,
    with_amounts: true,
});
// A refused download comes back with its errors on the page.
const batchErrors = computed(
    () =>
        ({ ...usePage().props.errors, ...batch.errors }) as Record<
            string,
            string | undefined
        >,
);
const batchPart = ref('');
const batchZip = (format: string) =>
    ReportController.batchZip.url({
        query: {
            period_from: batch.period_from,
            period_to: batch.period_to,
            format,
            ...(batchPart.value ? { part: batchPart.value } : {}),
        },
    });

// "Create invoice" asks first, with the choice of lines (S-0961).
const invoicing = ref<{ id: string; label: string } | null>(null);
const invoiceOpen = computed({
    get: () => invoicing.value !== null,
    set: (value: boolean) => {
        if (!value) {
            invoicing.value = null;
        }
    },
});
const invoiceForm = useForm({ report_id: '', group_by: 'package' });
const invoiceErrors = computed(
    () => invoiceForm.errors as Record<string, string | undefined>,
);
const groupings = computed(() =>
    ['package', 'role'].map((value) => ({
        value,
        text: t(`service_reports:group_by.${value}`),
    })),
);

function askInvoice(id: string, label: string): void {
    invoiceForm.clearErrors();
    invoiceForm.report_id = id;
    invoiceForm.group_by = 'package';
    invoicing.value = { id, label };
}

function createInvoice(): void {
    if (props.invoiceUrl !== null) {
        invoiceForm.post(props.invoiceUrl, { preserveScroll: true });
    }
}

// What "Generate" sends, and the preview beside it (S-1703).
const input = computed(() => ({
    project_id: wide.value ? null : form.project_id,
    period_from: form.period_from,
    period_to: form.period_to,
    with_amounts: form.with_amounts && mayAmounts.value,
    scope: form.scope,
    scope_id: form.scope === 'project' ? null : form.scope_id,
    look: form.look,
    keep_look: form.keep_look,
}));

function submit(): void {
    form.transform(() => input.value).post(ReportController.store.url(), {
        preserveScroll: true,
        onSuccess: () => (open.value = false),
    });
}
</script>

<template>
    <Head :title="$t('service_reports:title')" />

    <div class="space-y-6 px-4 py-6">
        <div
            class="flex flex-wrap items-start justify-between gap-4 [&>header]:mb-0"
        >
            <Heading
                :title="$t('service_reports:title')"
                about="report"
                :description="$t('service_reports:description')"
            />
            <div class="flex flex-wrap gap-2">
                <Button
                    v-if="templatesUrl"
                    :as="Link"
                    :href="templatesUrl"
                    variant="secondary"
                    data-test="report-templates"
                    >{{ $t('service_reports:template.open') }}</Button
                >
                <Button
                    v-if="projects.length > 0 || reports.length > 0"
                    variant="secondary"
                    data-test="batch"
                    @click="batchOpen = true"
                    >{{ $t('service_reports:batch.title') }}</Button
                >
                <Button
                    v-if="maySend && (reports.length > 0 || filtered)"
                    variant="secondary"
                    data-test="send-reports"
                    @click="sendOpen = true"
                    ><Mail class="size-4" />{{
                        $t('service_reports:send.title')
                    }}</Button
                >
                <Button
                    v-if="projects.length > 0"
                    data-test="new-report"
                    @click="open = true"
                    ><Plus class="size-4" />{{
                        $t('service_reports:new')
                    }}</Button
                >
            </div>
        </div>
        <SavedViews :saved="saved" :address="filters" />
        <ChoiceFilters
            v-if="reports.length > 0 || filtered"
            :url="ReportController.index.url()"
            :filters="filters"
            :fields="filterFields"
        />
        <EmptyState
            v-if="reports.length === 0"
            :icon="FileText"
            :title="
                filtered
                    ? $t('core:list.no_match')
                    : $t('service_reports:empty')
            "
            :description="filtered ? undefined : $t('core:what.report.is')"
        >
            <Button
                v-if="projects.length > 0 && !filtered"
                variant="secondary"
                data-test="new-report-empty"
                @click="open = true"
                >{{ $t('service_reports:new') }}</Button
            >
        </EmptyState>
        <InputError
            :message="(action.errors as Record<string, string>).report"
        />
        <div
            v-if="reports.length > 0"
            class="relative overflow-x-auto rounded-lg border"
        >
            <table class="w-full text-sm">
                <thead class="bg-muted/50 text-muted-foreground">
                    <tr>
                        <th
                            v-for="c in [
                                'number',
                                'version',
                                'status',
                                'project',
                                'period',
                                'download',
                            ]"
                            :key="c"
                            scope="col"
                            class="px-4 py-2 text-start font-medium"
                        >
                            {{ $t(`service_reports:field.${c}`) }}
                        </th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="r in reports" :key="r.id" class="border-t">
                        <td class="px-4 py-2">
                            <bdi class="font-mono text-xs whitespace-nowrap">{{
                                r.number
                            }}</bdi>
                        </td>
                        <td class="px-4 py-2 tabular-nums">
                            <bdi>{{ r.version }}</bdi>
                        </td>
                        <td class="px-4 py-2">
                            <Badge
                                :variant="
                                    r.status === 'approved'
                                        ? 'default'
                                        : r.status === 'outdated'
                                          ? 'destructive'
                                          : 'secondary'
                                "
                                >{{
                                    $t(`service_reports:status.${r.status}`)
                                }}</Badge
                            >
                            <SentTo :sent="r.sent" />
                        </td>
                        <td class="px-4 py-2">
                            <bdi>{{ r.project }}</bdi>
                            <bdi
                                v-if="r.scope"
                                class="block text-xs text-muted-foreground"
                                >{{ r.scope }}</bdi
                            >
                            <span
                                v-if="r.inside"
                                class="block text-xs text-muted-foreground"
                                >{{
                                    $t('service_reports:document.internal')
                                }}</span
                            >
                            <span
                                v-if="r.left_out > 0"
                                class="block text-xs text-destructive"
                                >{{
                                    $t(
                                        r.inside
                                            ? 'service_reports:document.left_out_person'
                                            : 'service_reports:document.left_out',
                                        { count: r.left_out },
                                    )
                                }}</span
                            >
                        </td>
                        <td class="px-4 py-2">
                            <bdi
                                >{{ formatDay(r.from) }} -
                                {{ formatDay(r.to) }}</bdi
                            >
                        </td>
                        <td class="flex flex-wrap gap-2 px-4 py-2">
                            <Button as-child size="sm" variant="secondary"
                                ><a :href="r.downloads.pdf" download>{{
                                    $t('service_reports:pdf')
                                }}</a></Button
                            >
                            <PdfPreview
                                :url="r.downloads.pdf"
                                :name="`${$t('service_reports:document.title')} ${r.label}`"
                                ><Button size="sm" variant="ghost">{{
                                    $t('core:preview.open')
                                }}</Button></PdfPreview
                            >
                            <Button as-child size="sm" variant="ghost"
                                ><a :href="r.downloads.docx" download>{{
                                    $t('service_reports:docx')
                                }}</a></Button
                            >
                            <Button as-child size="sm" variant="ghost"
                                ><a :href="r.downloads.xlsx" download>{{
                                    $t('service_reports:xlsx')
                                }}</a></Button
                            >
                            <Button as-child size="sm" variant="ghost"
                                ><a :href="r.downloads.csv" download>{{
                                    $t('service_reports:csv')
                                }}</a></Button
                            >
                            <Button
                                size="sm"
                                variant="ghost"
                                data-test="report-figures"
                                @click="showFigures(r.id, r.label)"
                                >{{
                                    $t('service_reports:figures.open')
                                }}</Button
                            >
                            <Button
                                v-if="r.may_approve"
                                size="sm"
                                data-test="approve-report"
                                :disabled="action.processing"
                                @click="approve(r.id)"
                                >{{ $t('service_reports:approve') }}</Button
                            >
                            <Button
                                v-if="r.may_version"
                                size="sm"
                                variant="outline"
                                data-test="new-version"
                                :disabled="action.processing"
                                @click="newVersion(r.id)"
                                >{{ $t('service_reports:new_version') }}</Button
                            >
                            <Button
                                v-if="r.may_invoice"
                                size="sm"
                                variant="outline"
                                data-test="create-invoice"
                                @click="askInvoice(r.id, r.label)"
                                >{{
                                    $t('service_reports:create_invoice')
                                }}</Button
                            >
                            <Button
                                v-if="r.invoice"
                                as-child
                                size="sm"
                                variant="link"
                                ><Link :href="r.invoice">{{
                                    $t('service_reports:invoice')
                                }}</Link></Button
                            >
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
    </div>

    <FormDialog
        v-model:open="invoiceOpen"
        :title="$t('service_reports:create_invoice')"
        :description="
            $t('service_reports:invoice_confirm', {
                number: invoicing?.label ?? '',
            })
        "
        :save="$t('service_reports:create_invoice')"
        :processing="invoiceForm.processing"
        @submit="createInvoice"
    >
        <SelectField
            v-model="invoiceForm.group_by"
            name="group_by"
            :label="$t('service_reports:field.group_by')"
            :errors="invoiceErrors"
            :options="groupings"
        />
        <InputError class="sm:col-span-2" :message="invoiceErrors.report_id" />
    </FormDialog>

    <FormDialog
        v-model:open="open"
        :title="$t('service_reports:new')"
        :save="$t('service_reports:generate')"
        :processing="form.processing"
        :steps="[$t('service_reports:preview.edit'), $t('core:preview.open')]"
        @submit="submit"
    >
        <SelectField
            v-model="form.scope"
            name="scope"
            :label="$t('service_reports:field.preset')"
            :errors="errors"
            :options="presets"
        />
        <SelectField
            v-if="!wide"
            v-model="form.project_id"
            name="project_id"
            :label="$t('service_reports:field.project')"
            :errors="errors"
            :options="projects"
        />
        <div v-if="mayAmounts" class="self-end">
            <label class="flex min-h-10 items-center gap-2 text-sm"
                ><input v-model="form.with_amounts" type="checkbox" />{{
                    $t('service_reports:field.with_amounts')
                }}</label
            >
            <InputError :message="errors.with_amounts" />
        </div>
        <SelectField
            v-if="form.scope !== 'project'"
            v-model="form.scope_id"
            name="scope_id"
            :label="$t(`service_reports:preset.${form.scope}`)"
            :errors="errors"
            :options="items"
        />
        <SelectField
            v-model="period"
            name="period"
            :label="$t('service_reports:field.period')"
            :errors="errors"
            :options="periodChoices"
        />
        <TextField
            v-model="form.period_from"
            name="period_from"
            type="date"
            :label="$t('service_reports:field.from')"
            :errors="errors"
            required
            @update:model-value="customPeriod"
        />
        <TextField
            v-model="form.period_to"
            name="period_to"
            type="date"
            :label="$t('service_reports:field.to')"
            :errors="errors"
            required
            @update:model-value="customPeriod"
        />
        <ReportLook
            v-model:look="form.look"
            v-model:keep="form.keep_look"
            :amounts="form.with_amounts && mayAmounts"
            :person="form.scope === 'person'"
            :wide="wide"
            :company="companyName"
            :languages="languages"
            :errors="errors"
        />
        <!-- The report as it would print, from what is chosen here; nothing is stored (S-1703). -->
        <template #preview>
            <PdfPreview
                :url="ReportController.livePreview.url()"
                :body="input"
                :name="$t('core:preview.open')"
            />
        </template>
    </FormDialog>
    <Dialog v-model:open="figuresOpen">
        <DialogContent
            class="max-h-[90vh] overflow-y-auto sm:max-w-2xl"
            data-test="report-figures-dialog"
        >
            <DialogHeader>
                <DialogTitle>{{ figuresTitle }}</DialogTitle>
                <DialogDescription>{{
                    figures
                        ? $t('service_reports:figures.total', {
                              time: hoursMinutes(figures.minutes),
                          })
                        : figuresFailed
                          ? $t('service_reports:figures.failed')
                          : $t('service_reports:figures.loading')
                }}</DialogDescription>
            </DialogHeader>
            <div v-if="figures" class="space-y-6">
                <BarList
                    v-if="figures.people.length > 0"
                    :title="$t('service_reports:figures.people')"
                    :rows="asBars(figures.people)"
                    :format="hoursMinutes"
                />
                <BarList
                    :title="$t('service_reports:figures.packages')"
                    :rows="asBars(figures.packages)"
                    :format="hoursMinutes"
                />
            </div>
        </DialogContent>
    </Dialog>

    <SendReports v-if="maySend" v-model:open="sendOpen" :from="from" :to="to" />

    <FormDialog
        v-model:open="batchOpen"
        :title="$t('service_reports:batch.title')"
        :description="$t('service_reports:batch.description')"
        :save="$t('service_reports:batch.create')"
        :processing="batch.processing"
        @submit="
            batch.post(ReportController.batch.url(), {
                preserveScroll: true,
                onSuccess: () => (batchOpen = false),
            })
        "
    >
        <TextField
            v-model="batch.period_from"
            name="period_from"
            type="date"
            :label="$t('service_reports:field.from')"
            :errors="batchErrors"
            required
        />
        <TextField
            v-model="batch.period_to"
            name="period_to"
            type="date"
            :label="$t('service_reports:field.to')"
            :errors="batchErrors"
            required
        />
        <label class="flex items-center gap-2 text-sm sm:col-span-2"
            ><input v-model="batch.with_amounts" type="checkbox" />{{
                $t('service_reports:batch.with_amounts')
            }}</label
        >
        <div class="space-y-2 text-sm sm:col-span-2">
            <p>{{ $t('service_reports:batch.download') }}</p>
            <TextField
                v-model="batchPart"
                name="part"
                type="number"
                :label="$t('service_reports:batch.part')"
                :errors="batchErrors"
            />
            <div class="flex flex-wrap gap-2">
                <Button
                    v-for="f in ['pdf', 'docx', 'xlsx', 'csv']"
                    :key="f"
                    as-child
                    size="sm"
                    variant="secondary"
                    ><a
                        :href="batchZip(f)"
                        :aria-label="`${$t('service_reports:batch.download')} ${f.toUpperCase()}`"
                        >{{ f.toUpperCase() }}</a
                    ></Button
                >
            </div>
        </div>
    </FormDialog>
</template>
