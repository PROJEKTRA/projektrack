<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { Pencil, Receipt, Trash2 } from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import ExpenseController from '@/actions/Modules/Expenses/Http/ExpenseController';
import PayeeAccountController from '@/actions/Modules/Expenses/Http/PayeeAccountController';
import CurrencyField from '@/components/CurrencyField.vue';
import FormDialog from '@/components/FormDialog.vue';
import EmptyState from '@/components/EmptyState.vue';
import FileDrop from '@/components/FileDrop.vue';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import SelectField from '@/components/SelectField.vue';
import TextField from '@/components/TextField.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { t } from '@/i18n/strings';
import { inMiles } from '@/lib/miles';
import ExpenseTable from '../components/ExpenseTable.vue';
import ExpenseTabs from '../components/ExpenseTabs.vue';
import MonthNav from '../components/MonthNav.vue';
import PaidBadge from '../components/PaidBadge.vue';
import { decimal, ratesOn, typed } from '../figures';
import type { Expense, Rate, Tabs } from '../types';

const props = defineProps<{
    month: string;
    previous: string;
    next: string;
    expenses: Expense[];
    projects: { value: string; text: string }[];
    rates: Rate[];
    types: string[];
    rated: string[];
    currency: string;
    today: string;
    canSubmit: boolean;
    /** The dashboard asked for a new expense. */
    newDialog?: boolean;
    tabs: Tabs;
}>();

defineOptions({
    layout: () => ({
        breadcrumbs: [
            { title: t('expenses:title'), href: ExpenseController.index() },
        ],
    }),
});

const chosen = ref<string[]>([]);
// Never hand in what is no longer on the page.
watch(
    () => props.expenses,
    (rows) =>
        (chosen.value = chosen.value.filter((id) =>
            rows.some((r) => r.id === id && editable(r)),
        )),
);
const open = ref(false);
const editing = ref<Expense | null>(null);
const removing = ref<Expense | null>(null);

function editable(e: Expense): boolean {
    return ['draft', 'rejected'].includes(e.status);
}

const form = useForm({
    project_id: '',
    type: 'mileage',
    spent_on: props.today,
    description: '',
    quantity: '' as string | null,
    rate_id: '',
    amount: '' as string | null,
    tax: '' as string | null,
    currency: props.currency,
    rebillable: true,
    receipt: null as File | null,
});
const errors = computed(
    () => form.errors as Record<string, string | undefined>,
);
const isRated = computed(() => props.rated.includes(form.type));
// The day once it is written to the end: on the way to it the field reads as other days, with other rates and projects.
const day = ref(props.today);
const choices = computed(() => ratesOn(props.rates, form.type, day.value));
// A project that is closed by now stays in the list of its own expense.
const projectChoices = computed(() => {
    const e = editing.value;

    return e && !props.projects.some((p) => p.value === e.project_id)
        ? [...props.projects, { value: e.project_id, text: e.project }]
        : props.projects;
});

watch([choices, isRated], () => {
    if (!choices.value.some((r) => r.id === form.rate_id)) {
        form.rate_id = choices.value[0]?.id ?? '';
    }
});

// Other projects on another day, for example one that ended last week.
watch(day, (on) => {
    if (open.value && on <= props.today) {
        router.reload({ data: { on }, only: ['projects'] });
    }
});
watch(projectChoices, (list) => {
    if (!list.some((p) => p.value === form.project_id)) {
        form.project_id = list[0]?.value ?? '';
    }
});

function start(expense: Expense | null): void {
    editing.value = expense;
    form.clearErrors();
    form.project_id = expense?.project_id ?? props.projects[0]?.value ?? '';
    form.type = expense?.type ?? 'mileage';
    form.spent_on = expense?.spent_on ?? props.today;
    day.value = form.spent_on;
    form.description = expense?.description ?? '';
    form.quantity = expense?.quantity ?? '';
    form.rate_id = expense?.rate_id ?? choices.value[0]?.id ?? '';
    form.currency = expense?.currency ?? props.currency;
    form.amount = expense ? typed(expense.amount_minor, expense.currency) : '';
    form.tax = expense?.tax_minor
        ? typed(expense.tax_minor, expense.currency)
        : '';
    form.rebillable = expense?.rebillable ?? true;
    form.receipt = null;
    open.value = true;
}

// From the quick action of the dashboard: the dialog opens at once and the address is cleaned.
if (props.newDialog) {
    start(null);
    router.replace({
        url: ExpenseController.index.url(),
        props: (current) => ({ ...current, newDialog: false }),
        preserveState: true,
        preserveScroll: true,
    });
}

function save(): void {
    const url = editing.value
        ? ExpenseController.update.url(editing.value.id)
        : ExpenseController.store.url();
    form.transform((data) => ({
        ...data,
        ...(isRated.value
            ? { amount: null, tax: null, currency: null }
            : { quantity: null, rate_id: null }),
    })).post(url, {
        preserveScroll: true,
        onSuccess: () => (open.value = false),
    });
}

const submission = useForm({ ids: [] as string[] });

function submit(): void {
    submission.ids = chosen.value;
    submission.post(ExpenseController.submit.url(), {
        preserveScroll: true,
        onSuccess: () => (chosen.value = []),
    });
}

const removal = useForm({});

function remove(): void {
    if (removing.value) {
        removal.delete(ExpenseController.destroy.url(removing.value.id), {
            preserveScroll: true,
            onSuccess: () => (removing.value = null),
        });
    }
}
</script>

<template>
    <Head :title="$t('expenses:title')" />

    <div class="space-y-6 px-4 py-6">
        <div
            class="flex flex-wrap items-start justify-between gap-4 [&>header]:mb-0"
        >
            <Heading
                :title="$t('expenses:title')"
                about="expense"
                :description="$t('expenses:description')"
            />
            <Button
                v-if="canSubmit"
                variant="ghost"
                as-child
                data-test="payee-link"
            >
                <Link :href="PayeeAccountController.show.url()">{{
                    $t('expenses:payee.link')
                }}</Link>
            </Button>
            <Button
                v-if="canSubmit"
                data-test="new-expense"
                @click="start(null)"
                >{{ $t('expenses:new') }}</Button
            >
        </div>
        <ExpenseTabs :tabs="tabs" current="own" />
        <div class="flex justify-end">
            <MonthNav
                :month="month"
                :previous="previous"
                :next="next"
                :to="
                    (m) => ExpenseController.index.url({ query: { month: m } })
                "
            />
        </div>
        <EmptyState
            v-if="expenses.length === 0"
            :icon="Receipt"
            :title="$t('expenses:empty')"
            :description="$t('core:what.expense.is')"
        >
            <Button
                v-if="canSubmit"
                data-test="new-expense-empty"
                @click="start(null)"
                >{{ $t('expenses:new') }}</Button
            >
        </EmptyState>
        <template v-else>
            <ExpenseTable
                v-slot="{ row }"
                v-model="chosen"
                :rows="expenses"
                :choosable="editable"
                last="status"
            >
                <div class="flex flex-wrap items-center gap-1">
                    <Badge variant="secondary">{{
                        $t(`expenses:status.${row.status}`)
                    }}</Badge>
                    <PaidBadge
                        v-if="row.paid_back_on"
                        :on="row.paid_back_on"
                        :reference="row.paid_reference"
                    />
                    <span
                        v-if="row.decided"
                        class="basis-full text-xs text-muted-foreground"
                        data-test="decided-by"
                        >{{
                            $t('expenses:approvals.by', {
                                by: row.decided.for
                                    ? $t('expenses:approvals.by_for', {
                                          by: row.decided.by,
                                          for: row.decided.for,
                                      })
                                    : row.decided.by,
                            })
                        }}</span
                    >
                    <template v-if="canSubmit && editable(row)">
                        <Button
                            size="icon"
                            variant="ghost"
                            :aria-label="`${$t('expenses:edit')}: ${row.description}`"
                            @click="start(row)"
                            ><Pencil class="size-4"
                        /></Button>
                        <Button
                            size="icon"
                            variant="ghost"
                            :aria-label="`${$t('expenses:remove')}: ${row.description}`"
                            @click="
                                removal.clearErrors();
                                removing = row;
                            "
                            ><Trash2 class="size-4"
                        /></Button>
                    </template>
                </div>
                <bdi
                    v-if="row.status === 'rejected'"
                    class="block text-destructive"
                    >{{ row.reject_reason }}</bdi
                >
            </ExpenseTable>
            <Button
                v-if="canSubmit"
                :disabled="chosen.length === 0 || submission.processing"
                data-test="submit-expenses"
                @click="submit"
                >{{ $t('expenses:submit') }}</Button
            >
            <InputError
                :message="(submission.errors as Record<string, string>).ids"
            />
        </template>
    </div>

    <FormDialog
        v-model:open="open"
        :title="editing ? $t('expenses:edit') : $t('expenses:new')"
        :save="$t('expenses:save')"
        :processing="form.processing"
        wide
        @submit="save"
    >
        <!-- From 1024 px the receipt takes the left half and the details stand on the right (S-1742). -->
        <div class="grid gap-x-6 gap-y-5 sm:col-span-2 lg:grid-cols-2">
            <!-- The receipt first (S-1742): the fields are filled from what it says. -->
            <FileDrop
                v-model="form.receipt"
                class="lg:grid-rows-[1fr_auto] lg:content-stretch"
                name="receipt"
                accept="application/pdf,image/png,image/jpeg,image/webp"
                :label="$t('expenses:field.receipt')"
                :help="
                    editing?.receipt
                        ? $t('expenses:receipt_replace')
                        : $t('expenses:receipt_help')
                "
                :error="errors.receipt"
                :hint="
                    $page.props.modules?.includes('einvoice_inbound')
                        ? $t('core:what.vs.expense_incoming')
                        : undefined
                "
            />
            <div class="grid content-start gap-x-4 gap-y-5 sm:grid-cols-2">
                <SelectField
                    v-model="form.type"
                    name="type"
                    :label="$t('expenses:field.type')"
                    :errors="errors"
                    :options="
                        types.map((value) => ({
                            value,
                            text: $t(`expenses:type.${value}`),
                        }))
                    "
                />
                <TextField
                    v-model="form.spent_on"
                    name="spent_on"
                    type="date"
                    :label="$t('expenses:field.spent_on')"
                    :errors="errors"
                    required
                    @change="day = form.spent_on || day"
                />
                <SelectField
                    v-model="form.project_id"
                    class="sm:col-span-2"
                    name="project_id"
                    :label="$t('expenses:field.project')"
                    :errors="errors"
                    :options="projectChoices"
                />
                <p
                    v-if="projectChoices.length === 0"
                    class="text-sm text-destructive sm:col-span-2"
                >
                    {{ $t('expenses:no_projects') }}
                </p>
                <TextField
                    v-model="form.description"
                    class="sm:col-span-2"
                    name="description"
                    :maxlength="191"
                    :label="$t('expenses:field.description')"
                    :errors="errors"
                    required
                />
                <template v-if="isRated">
                    <TextField
                        v-model="form.quantity"
                        name="quantity"
                        inputmode="decimal"
                        :label="$t(inMiles(`expenses:quantity.${form.type}`))"
                        :errors="errors"
                        required
                    />
                    <SelectField
                        v-if="choices.length"
                        v-model="form.rate_id"
                        name="rate_id"
                        :label="$t('expenses:field.rate')"
                        :errors="errors"
                        :options="
                            choices.map((r) => ({
                                value: r.id,
                                text: `${r.name}: ${decimal(r.rate, 2)} ${r.currency}`,
                            }))
                        "
                    />
                    <p v-else class="text-sm text-destructive">
                        {{
                            $t(
                                tabs.manage
                                    ? 'expenses:errors.rate_own'
                                    : 'expenses:errors.rate',
                            )
                        }}
                    </p>
                </template>
                <template v-else>
                    <TextField
                        v-model="form.amount"
                        name="amount"
                        inputmode="decimal"
                        :label="$t('expenses:field.amount_paid')"
                        :errors="errors"
                        required
                    />
                    <CurrencyField
                        v-model="form.currency"
                        name="currency"
                        :label="$t('expenses:field.currency')"
                        :errors="errors"
                    />
                    <TextField
                        v-model="form.tax"
                        name="tax"
                        inputmode="decimal"
                        :label="$t('expenses:field.tax')"
                        :hint="$t('expenses:hint.tax')"
                        :errors="errors"
                    />
                </template>
                <label class="flex items-center gap-2 text-sm sm:col-span-2"
                    ><input v-model="form.rebillable" type="checkbox" />{{
                        $t('expenses:field.rebillable')
                    }}</label
                >
                <InputError class="sm:col-span-2" :message="errors.expense" />
            </div>
        </div>
    </FormDialog>

    <FormDialog
        :open="removing !== null"
        :title="$t('expenses:remove')"
        :description="$t('expenses:remove_description')"
        :save="$t('expenses:remove')"
        :processing="removal.processing"
        @update:open="removing = null"
        @submit="remove"
    >
        <bdi class="sm:col-span-2">{{ removing?.description }}</bdi>
        <InputError
            class="sm:col-span-2"
            :message="(removal.errors as Record<string, string>).expense"
        />
    </FormDialog>
</template>
