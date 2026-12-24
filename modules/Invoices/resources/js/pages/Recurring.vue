<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import InvoiceTabs from '../components/InvoiceTabs.vue';
import { Head, router, useForm } from '@inertiajs/vue3';
import { Repeat } from '@lucide/vue';
import { computed, ref } from 'vue';
import RecurringInvoiceController from '@/actions/Modules/Invoices/Http/RecurringInvoiceController';
import EmptyState from '@/components/EmptyState.vue';
import FormDialog from '@/components/FormDialog.vue';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import SelectField from '@/components/SelectField.vue';
import TextField from '@/components/TextField.vue';
import { Button } from '@/components/ui/button';
import { formatDay, formatMoney } from '@/i18n/formats';
import { t } from '@/i18n/strings';
import LinesEditor from '../components/LinesEditor.vue';
import type { Line } from '../components/LinesEditor.vue';

type Plan = {
    id: string;
    company_id: string;
    company: string;
    title: string;
    starts_on: string;
    ends_on: string | null;
    months: number;
    in_advance: boolean;
    currency: string;
    net_minor: number;
    periods_done: number;
    next_on: string | null;
    problem: string | null;
    lines: Line[];
    contract?: string | null;
    contract_id?: string | null;
};

type Uncovered = {
    id: string;
    number: string;
    company_id: string;
    company: string;
    currency: string | null;
    start_date: string | null;
    end_date: string | null;
};

const props = defineProps<{
    plans: Plan[];
    companies: { value: string; text: string }[];
    canCreate: boolean;
    /** Retainer and maintenance contracts without a monthly invoice (S-1722). */
    uncovered?: Uncovered[];
    /** The contract page asked to set one up. */
    setUp?: string | null;
}>();

defineOptions({
    layout: () => ({
        // The tabs above lead back to the list of invoices.
        breadcrumbs: [
            {
                title: t('invoices:recurring.title'),
                href: RecurringInvoiceController.index(),
            },
        ],
    }),
});

const open = ref(false);
const editing = ref<Plan | null>(null);
const deleting = ref<Plan | null>(null);
// Periods are counted from the first day, so it is fixed once one is billed.
const fixed = computed(() => (editing.value?.periods_done ?? 0) > 0);
const form = useForm({
    company_id: '',
    title: '',
    starts_on: '',
    ends_on: '',
    months: '1',
    timing: 'arrears',
    lines: [] as Line[],
    contract_id: '',
});
// The contract a new plan is made from: its client is fixed.
const agreed = ref<Uncovered | null>(null);
const errors = computed(
    () => form.errors as Record<string, string | undefined>,
);

function edit(plan: Plan | null): void {
    editing.value = plan;
    form.clearErrors();
    form.company_id = plan?.company_id ?? props.companies[0]?.value ?? '';
    form.title = plan?.title ?? '';
    form.starts_on = plan?.starts_on ?? '';
    form.ends_on = plan?.ends_on ?? '';
    form.months = String(plan?.months ?? 1);
    form.timing = plan?.in_advance ? 'advance' : 'arrears';
    form.lines = (plan?.lines ?? []).map((l) => ({ ...l }));
    form.contract_id = plan?.contract_id ?? '';
    agreed.value = null;
    open.value = true;
}

/** A new plan filled from the contract; the amount is typed by the person. */
function fromContract(contract: Uncovered): void {
    edit(null);
    agreed.value = contract;
    form.contract_id = contract.id;
    form.company_id = contract.company_id;
    form.title = contract.number;
    form.starts_on = contract.start_date ?? '';
    form.ends_on = contract.end_date ?? '';
    form.lines = [
        {
            description: t('invoices:recurring.contract_line', {
                number: contract.number,
            }),
            quantity: '1',
            unit: 'flat',
            unit_price: '',
            rate_class: 'standard',
        },
    ];
}

// Contracts a plan made by hand can be linked to: those of its client that have none.
const linkable = computed(() =>
    editing.value && !editing.value.contract_id
        ? (props.uncovered ?? []).filter(
              (c) => c.company_id === editing.value?.company_id,
          )
        : [],
);

/** Whether the client has a plan by hand, which may be the one meant. */
function unlinked(contract: Uncovered): boolean {
    return props.plans.some(
        (p) => p.company_id === contract.company_id && !p.contract_id,
    );
}

const asked = props.uncovered?.find((c) => c.id === props.setUp);

if (asked) {
    fromContract(asked);
}

function save(): void {
    const action = editing.value
        ? RecurringInvoiceController.update(editing.value.id)
        : RecurringInvoiceController.store();
    form.transform(({ timing, months, ...data }) => ({
        ...data,
        months: Number(months),
        in_advance: timing === 'advance',
    })).submit(action, {
        preserveScroll: true,
        onSuccess: () => (open.value = false),
    });
}

function remove(): void {
    if (deleting.value) {
        router.delete(
            RecurringInvoiceController.destroy.url(deleting.value.id),
            { preserveScroll: true, onFinish: () => (deleting.value = null) },
        );
    }
}
</script>

<template>
    <Head :title="$t('invoices:recurring.title')" />

    <div class="space-y-6 px-4 py-6">
        <div
            class="flex flex-wrap items-start justify-between gap-4 [&>header]:mb-0"
        >
            <Heading
                :title="$t('invoices:recurring.title')"
                :description="$t('invoices:recurring.description')"
            />
            <Button
                v-if="canCreate"
                data-test="new-recurring"
                @click="edit(null)"
                >{{ $t('invoices:recurring.new') }}</Button
            >
        </div>
        <InvoiceTabs current="recurring" />
        <EmptyState
            v-if="plans.length === 0"
            :icon="Repeat"
            :title="$t('invoices:recurring.empty')"
        >
            <Button
                v-if="canCreate"
                variant="secondary"
                data-test="new-recurring-empty"
                @click="edit(null)"
                >{{ $t('invoices:recurring.new') }}</Button
            >
        </EmptyState>
        <div v-else class="relative overflow-x-auto rounded-lg border">
            <table class="w-full text-sm">
                <thead class="bg-muted/50 text-muted-foreground">
                    <tr>
                        <th
                            v-for="c in [
                                'title',
                                'company',
                                'rhythm',
                                'net',
                                'next_on',
                                'ends_on',
                            ]"
                            :key="c"
                            scope="col"
                            class="px-4 py-2 text-start font-medium"
                        >
                            {{ $t(`invoices:recurring.field.${c}`) }}
                        </th>
                        <th v-if="canCreate" class="px-4 py-2">
                            <span class="sr-only">{{
                                $t('invoices:recurring.edit')
                            }}</span>
                        </th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="p in plans" :key="p.id" class="border-t">
                        <td class="px-4 py-2">
                            <bdi>{{ p.title }}</bdi>
                            <span
                                v-if="p.contract"
                                class="block text-muted-foreground"
                                data-test="plan-contract"
                                >{{
                                    $t('invoices:recurring.contract', {
                                        number: p.contract,
                                    })
                                }}</span
                            >
                            <span
                                v-if="p.problem"
                                class="block text-destructive"
                                role="status"
                                >{{
                                    $t('invoices:recurring.problem', {
                                        reason: p.problem,
                                    })
                                }}</span
                            >
                        </td>
                        <td class="px-4 py-2">
                            <bdi>{{ p.company }}</bdi>
                        </td>
                        <td class="px-4 py-2">
                            {{ $t(`invoices:recurring.months.${p.months}`) }},
                            {{
                                $t(
                                    `invoices:recurring.timing.${p.in_advance ? 'advance' : 'arrears'}`,
                                )
                            }}
                        </td>
                        <td class="px-4 py-2 whitespace-nowrap tabular-nums">
                            <bdi>{{
                                formatMoney(p.net_minor, p.currency)
                            }}</bdi>
                        </td>
                        <td class="px-4 py-2">
                            <bdi>{{
                                p.next_on
                                    ? formatDay(p.next_on)
                                    : $t('invoices:recurring.done')
                            }}</bdi>
                        </td>
                        <td class="px-4 py-2">
                            <bdi>{{ p.ends_on && formatDay(p.ends_on) }}</bdi>
                        </td>
                        <td
                            v-if="canCreate"
                            class="px-4 py-2 text-end whitespace-nowrap"
                        >
                            <Button
                                size="sm"
                                variant="ghost"
                                :aria-label="`${$t('invoices:recurring.edit')}: ${p.title}`"
                                @click="edit(p)"
                                >{{ $t('invoices:recurring.edit') }}</Button
                            >
                            <Button
                                size="sm"
                                variant="ghost"
                                :aria-label="`${$t('invoices:recurring.delete')}: ${p.title}`"
                                @click="deleting = p"
                                >{{ $t('invoices:recurring.delete') }}</Button
                            >
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
        <section
            v-if="uncovered?.length"
            class="space-y-2"
            data-test="uncovered"
        >
            <h2 class="text-lg font-semibold">
                {{ $t('invoices:recurring.uncovered') }}
            </h2>
            <ul class="divide-y rounded-lg border text-sm">
                <li
                    v-for="c in uncovered"
                    :key="c.id"
                    class="flex flex-wrap items-center justify-between gap-2 px-4 py-2"
                >
                    <span
                        ><bdi>{{ c.number }}</bdi> ·
                        <bdi>{{ c.company }}</bdi>
                        <span
                            v-if="unlinked(c)"
                            class="block text-muted-foreground"
                            data-test="has-plan"
                            >{{ $t('invoices:recurring.has_plan') }}</span
                        ></span
                    >
                    <Button
                        size="sm"
                        variant="secondary"
                        :data-test="`set-up-${c.id}`"
                        :aria-label="`${$t('invoices:recurring.set_up')}: ${c.number}`"
                        @click="fromContract(c)"
                        >{{ $t('invoices:recurring.set_up') }}</Button
                    >
                </li>
            </ul>
        </section>
    </div>

    <FormDialog
        v-model:open="open"
        :title="
            editing
                ? $t('invoices:recurring.edit')
                : $t('invoices:recurring.new')
        "
        :description="
            fixed
                ? $t('invoices:recurring.fixed_hint')
                : $t('invoices:recurring.past_hint')
        "
        :save="$t('invoices:recurring.save')"
        :processing="form.processing"
        @submit="save"
    >
        <TextField
            v-model="form.title"
            name="title"
            :maxlength="160"
            :label="$t('invoices:recurring.field.title')"
            :errors="errors"
            required
        />
        <span v-if="agreed" class="self-center" data-test="agreed-client"
            ><bdi>{{ agreed.company }}</bdi>
            <span v-if="agreed.currency" class="text-muted-foreground"
                >· <bdi>{{ agreed.currency }}</bdi></span
            ></span
        >
        <SelectField
            v-else-if="!editing"
            v-model="form.company_id"
            name="company_id"
            :label="$t('invoices:field.company')"
            :errors="errors"
            :options="companies"
        />
        <span v-else class="self-center"
            ><bdi>{{ editing.company }}</bdi></span
        >
        <SelectField
            v-if="linkable.length"
            v-model="form.contract_id"
            name="contract_id"
            :label="$t('invoices:recurring.link_contract')"
            :errors="errors"
            :options="[
                { value: '', text: $t('invoices:recurring.no_contract') },
                ...linkable.map((c) => ({ value: c.id, text: c.number })),
            ]"
        />
        <InputError
            v-else
            class="sm:col-span-2"
            :message="errors.contract_id"
        />
        <template v-if="!fixed">
            <TextField
                v-model="form.starts_on"
                name="starts_on"
                type="date"
                :label="$t('invoices:recurring.field.starts_on')"
                :errors="errors"
                required
            />
            <SelectField
                v-model="form.months"
                name="months"
                :label="$t('invoices:recurring.field.rhythm')"
                :errors="errors"
                :options="
                    ['1', '3', '6', '12'].map((value) => ({
                        value,
                        text: t(`invoices:recurring.months.${value}`),
                    }))
                "
            />
            <SelectField
                v-model="form.timing"
                name="in_advance"
                :label="$t('invoices:recurring.field.timing')"
                :errors="errors"
                :options="
                    ['arrears', 'advance'].map((value) => ({
                        value,
                        text: t(`invoices:recurring.timing.${value}`),
                    }))
                "
            />
        </template>
        <TextField
            v-model="form.ends_on"
            name="ends_on"
            type="date"
            :label="$t('invoices:recurring.field.ends_on_optional')"
            :errors="errors"
        />
        <InputError
            v-if="fixed"
            class="sm:col-span-2"
            :message="errors.starts_on"
        />
        <LinesEditor v-model="form.lines" :errors="errors" no-discount />
        <InputError class="sm:col-span-2" :message="errors.lines" />
    </FormDialog>
    <FormDialog
        :open="deleting !== null"
        :title="$t('invoices:recurring.delete')"
        :description="
            $t('invoices:recurring.delete_confirm', {
                title: deleting?.title ?? '',
            })
        "
        :save="$t('invoices:recurring.delete')"
        :processing="false"
        @update:open="deleting = null"
        @submit="remove"
    />
</template>
