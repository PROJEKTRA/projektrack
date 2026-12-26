<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { Head, Link, useForm } from '@inertiajs/vue3';
import { ClipboardCheck } from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import ExpenseController from '@/actions/Modules/Expenses/Http/ExpenseController';
import ChoiceFilters from '@/components/ChoiceFilters.vue';
import EmptyState from '@/components/EmptyState.vue';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import SavedViews from '@/components/SavedViews.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { formatDateTime, formatDay } from '@/i18n/formats';
import { t } from '@/i18n/strings';
import { monthChoices } from '@/lib/months';
import type { Address, SavedViewsBar } from '@/types/savedViews';
import ExpenseTable from '../components/ExpenseTable.vue';
import ExpenseTabs from '../components/ExpenseTabs.vue';
import MonthNav from '../components/MonthNav.vue';
import PaidBadge from '../components/PaidBadge.vue';
import type { Expense, Tabs } from '../types';

type Decided = Expense & {
    invoice: { number: string | null; href: string | null } | null;
};

const props = defineProps<{
    month: string;
    previous: string;
    next: string;
    waiting: Expense[];
    decided: Decided[];
    /** Most rows a list shows. */
    limit: number;
    /** When the lists were read. */
    seen: string;
    /** What the list of approved expenses shows: open or paid; empty for all. */
    payment: string | null;
    /** What the page is narrowed to, as in its address (S-1852). */
    address: Address;
    choices: Record<'people' | 'projects', { value: string; text: string }[]>;
    saved: SavedViewsBar;
    /** Whether the person may mark expenses as paid back. */
    canPay: boolean;
    /** Today in the time zone of the company. */
    today: string;
    /** Whose deputy the person is today (S-1844). */
    standsFor?: { name: string; until: string }[];
    tabs: Tabs;
}>();

defineOptions({
    layout: () => ({
        breadcrumbs: [
            {
                title: t('expenses:approvals.title'),
                href: ExpenseController.approvals(),
            },
        ],
    }),
});

const chosen = ref<string[]>([]);
const back = ref<string[]>([]);
const form = useForm({
    ids: [] as string[],
    decision: 'approve',
    reason: '',
    seen: '',
});
// Only rows that are still there and can still be chosen.
watch(
    () => [props.waiting, props.decided],
    () => {
        chosen.value = chosen.value.filter((id) =>
            props.waiting.some((r) => r.id === id),
        );
        back.value = back.value.filter((id) =>
            props.decided.some((r) => r.id === id),
        );
    },
);
const giveBack = useForm({
    ids: [] as string[],
    decision: 'reject',
    reason: '',
});
const payBack = useForm({
    ids: [] as string[],
    paid_back_on: props.today,
    reference: '',
});
const undo = useForm({
    ids: [] as string[],
    reason: '',
});
const errors = computed(
    () => form.errors as Record<string, string | undefined>,
);
const backErrors = computed(
    () => giveBack.errors as Record<string, string | undefined>,
);
const invoiceOf = (row: Expense) =>
    props.decided.find((d) => d.id === row.id)?.invoice ?? null;
// Who pays chooses any row; what a button may do depends on the rows chosen.
const choosable = (r: Expense) =>
    props.canPay || (invoiceOf(r) === null && !r.paid_back_on);
const picked = computed(() =>
    props.decided.filter((r) => back.value.includes(r.id)),
);
const canGiveBack = computed(
    () =>
        picked.value.length > 0 &&
        picked.value.every((r) => r.invoice === null && !r.paid_back_on),
);
const canMark = computed(
    () => picked.value.length > 0 && picked.value.every((r) => !r.paid_back_on),
);
const canUndo = computed(
    () =>
        picked.value.length > 0 && picked.value.every((r) => !!r.paid_back_on),
);
const payErrors = computed(
    () => payBack.errors as Record<string, string | undefined>,
);
const undoErrors = computed(
    () => undo.errors as Record<string, string | undefined>,
);
const filters = ['all', 'open', 'paid'] as const;
const onlyWaiting = computed(() => props.address.state === 'waiting');
// The person and the project stay chosen whatever the list below shows.
const narrowed = computed(() => {
    const { user_id, project_id } = props.address as Record<string, string>;

    return {
        ...(user_id ? { user_id } : {}),
        ...(project_id ? { project_id } : {}),
    };
});
const query = (payment: string | null) => ({
    ...narrowed.value,
    month:
        typeof props.address.month === 'string'
            ? props.address.month
            : props.month,
    ...(payment === null ? {} : { payment }),
});
const filterFields = computed(() => {
    const all = { value: '', text: t('core:list.all') };

    return [
        {
            name: 'state',
            label: t('expenses:approvals.filter'),
            options: [
                { value: '', text: t('expenses:approvals.everything') },
                {
                    value: 'waiting',
                    text: t('expenses:approvals.only_waiting'),
                },
            ],
        },
        {
            name: 'user_id',
            label: t('expenses:field.person'),
            options: [all, ...props.choices.people],
        },
        {
            name: 'project_id',
            label: t('expenses:field.project'),
            options: [all, ...props.choices.projects],
        },
        {
            name: 'month',
            label: t('core:list.month'),
            options: monthChoices(
                props.today,
                onlyWaiting.value
                    ? { text: t('core:list.all_months'), isThisMonth: false }
                    : { text: t('core:list.this_month'), isThisMonth: true },
                String(props.address.month ?? ''),
            ),
        },
    ];
});

function decide(decision: string): void {
    form.ids = chosen.value;
    form.decision = decision;
    form.seen = props.seen;
    form.post(ExpenseController.decide.url(), {
        preserveScroll: true,
        onSuccess: () => {
            chosen.value = [];
            form.reset();
        },
    });
}

function markPaid(): void {
    payBack.ids = back.value;
    payBack.post(ExpenseController.payBack.url(), {
        preserveScroll: true,
        onSuccess: () => {
            back.value = [];
            payBack.reference = '';
        },
    });
}

function undoPaid(): void {
    undo.ids = back.value;
    undo.reason = giveBack.reason;
    undo.post(ExpenseController.undoPayBack.url(), {
        preserveScroll: true,
        onSuccess: () => {
            back.value = [];
            giveBack.reset();
            undo.reset();
        },
    });
}

function returnApproved(): void {
    giveBack.ids = back.value;
    giveBack.post(ExpenseController.decide.url(), {
        preserveScroll: true,
        onSuccess: () => {
            back.value = [];
            giveBack.reset();
        },
    });
}
</script>

<template>
    <Head :title="$t('expenses:approvals.title')" />

    <div class="space-y-6 px-4 py-6">
        <Heading
            :title="$t('expenses:approvals.title')"
            :description="$t('expenses:approvals.description')"
        />
        <ExpenseTabs :tabs="tabs" current="approvals" />

        <p
            v-if="standsFor && standsFor.length > 0"
            class="rounded-lg border p-4 text-sm"
            role="status"
            data-test="stands-for"
        >
            {{
                $t('expenses:approvals.stands_for', {
                    people: standsFor
                        .map((s) => `${s.name} (${formatDay(s.until)})`)
                        .join(', '),
                })
            }}
        </p>

        <SavedViews :saved="saved" :address="address" />
        <ChoiceFilters
            :url="ExpenseController.approvals.url()"
            :filters="address"
            :fields="filterFields"
        />

        <EmptyState
            v-if="waiting.length === 0"
            :icon="ClipboardCheck"
            :title="$t('expenses:approvals.empty')"
        />
        <template v-else>
            <ExpenseTable
                v-slot="{ row }"
                v-model="chosen"
                :rows="waiting"
                last="status"
                >{{ $t(`expenses:status.${row.status}`) }}</ExpenseTable
            >
            <p
                v-if="waiting.length >= limit"
                class="text-sm text-muted-foreground"
            >
                {{ $t('expenses:cut', { count: limit }) }}
            </p>
            <div class="flex flex-wrap items-start gap-2">
                <Button
                    :disabled="chosen.length === 0 || form.processing"
                    data-test="approve"
                    @click="decide('approve')"
                    >{{ $t('expenses:approvals.approve') }}</Button
                >
                <div class="grid gap-1">
                    <Input
                        v-model="form.reason"
                        class="w-72"
                        maxlength="500"
                        dir="auto"
                        :placeholder="$t('expenses:approvals.reason')"
                        :aria-label="$t('expenses:approvals.reason')"
                    />
                    <InputError :message="errors.reason ?? errors.ids" />
                </div>
                <Button
                    variant="secondary"
                    :disabled="chosen.length === 0 || form.processing"
                    data-test="reject"
                    @click="decide('reject')"
                    >{{ $t('expenses:approvals.reject') }}</Button
                >
            </div>
        </template>

        <section v-if="!onlyWaiting" class="space-y-4">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <h2 class="font-medium">
                    {{ $t('expenses:approvals.approved') }}
                </h2>
                <MonthNav
                    :month="month"
                    :previous="previous"
                    :next="next"
                    :to="
                        (m) =>
                            ExpenseController.approvals.url({
                                query: {
                                    ...narrowed,
                                    ...(payment === null ? {} : { payment }),
                                    month: m,
                                },
                            })
                    "
                />
            </div>
            <div class="flex flex-wrap items-center gap-2">
                <span class="text-sm text-muted-foreground">{{
                    $t('expenses:approvals.filter')
                }}</span>
                <Button
                    v-for="f in filters"
                    :key="f"
                    as-child
                    size="sm"
                    :variant="(payment ?? 'all') === f ? 'default' : 'outline'"
                    ><Link
                        :href="
                            ExpenseController.approvals.url({
                                query: query(f === 'all' ? null : f),
                            })
                        "
                        :aria-current="
                            (payment ?? 'all') === f ? 'true' : undefined
                        "
                        :data-test="`filter-${f}`"
                        preserve-scroll
                        >{{ $t(`expenses:payment.${f}`) }}</Link
                    ></Button
                >
                <Button v-if="canPay" as-child size="sm" variant="secondary"
                    ><a
                        :href="
                            ExpenseController.export.url({
                                query: query(payment),
                            })
                        "
                        data-test="export"
                        >{{ $t('expenses:approvals.export') }}</a
                    ></Button
                >
            </div>
            <p
                v-if="payment === 'open' || payment === 'paid'"
                class="text-sm text-muted-foreground"
                data-test="payment-month-hint"
            >
                {{
                    $t(
                        payment === 'open'
                            ? 'expenses:approvals.open_all_months'
                            : 'expenses:approvals.paid_in_month',
                    )
                }}
            </p>
            <!-- With nothing waiting either, the card above says it already. -->
            <p
                v-if="decided.length === 0 && waiting.length > 0"
                class="text-muted-foreground"
            >
                {{ $t('expenses:empty') }}
            </p>
            <template v-else-if="decided.length > 0">
                <ExpenseTable
                    v-slot="{ row }"
                    v-model="back"
                    :rows="decided"
                    :choosable="choosable"
                    last="invoice"
                >
                    <div class="flex flex-wrap items-center gap-2">
                        <PaidBadge
                            :on="row.paid_back_on"
                            :reference="row.paid_reference"
                        />
                        <details
                            v-if="row.undone_payments?.length"
                            class="basis-full text-xs text-muted-foreground"
                            data-test="undone-payments"
                        >
                            <summary class="cursor-pointer py-1">
                                {{
                                    $t('expenses:payment.undone', {
                                        count: row.undone_payments.length,
                                    })
                                }}
                            </summary>
                            <ul class="space-y-1">
                                <li
                                    v-for="p in row.undone_payments"
                                    :key="p.undone_at"
                                >
                                    <bdi>{{
                                        $t('expenses:payment.undone_line', {
                                            day: formatDay(p.paid_back_on),
                                            paid_by: p.paid_by,
                                            when: formatDateTime(p.undone_at),
                                            undone_by: p.undone_by,
                                        })
                                    }}</bdi>
                                    <bdi v-if="p.reference" class="block">{{
                                        $t(
                                            'expenses:payment.undone_reference',
                                            {
                                                reference: p.reference,
                                            },
                                        )
                                    }}</bdi>
                                    <bdi class="block">{{ p.reason }}</bdi>
                                </li>
                            </ul>
                        </details>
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
                        <template v-if="invoiceOf(row)">
                            <Link
                                v-if="invoiceOf(row)?.href"
                                class="text-link underline-offset-4 hover:underline"
                                :href="invoiceOf(row)?.href ?? ''"
                                ><bdi>{{
                                    invoiceOf(row)?.number ??
                                    $t('expenses:draft_invoice')
                                }}</bdi></Link
                            >
                            <bdi v-else>{{
                                invoiceOf(row)?.number ??
                                $t('expenses:draft_invoice')
                            }}</bdi>
                        </template>
                    </div>
                </ExpenseTable>
                <p
                    v-if="decided.length >= limit"
                    class="text-sm text-muted-foreground"
                >
                    {{ $t('expenses:cut', { count: limit }) }}
                </p>
                <div class="flex flex-wrap items-start gap-2">
                    <div class="grid gap-1">
                        <Input
                            v-model="giveBack.reason"
                            class="w-72"
                            maxlength="500"
                            dir="auto"
                            :placeholder="$t('expenses:approvals.reason')"
                            :aria-label="$t('expenses:approvals.reason')"
                        />
                        <InputError
                            :message="
                                backErrors.reason ??
                                undoErrors.reason ??
                                backErrors.ids ??
                                undoErrors.ids
                            "
                        />
                    </div>
                    <Button
                        variant="secondary"
                        :disabled="!canGiveBack || giveBack.processing"
                        data-test="give-back"
                        @click="returnApproved"
                        >{{ $t('expenses:approvals.give_back') }}</Button
                    >
                    <Button
                        v-if="canPay"
                        variant="secondary"
                        :disabled="!canUndo || undo.processing"
                        data-test="undo-paid"
                        @click="undoPaid"
                        >{{ $t('expenses:approvals.undo') }}</Button
                    >
                </div>
                <p v-if="canPay" class="text-sm text-muted-foreground">
                    {{ $t('expenses:approvals.undo_help') }}
                </p>
                <div v-if="canPay" class="flex flex-wrap items-start gap-2">
                    <div class="grid gap-1">
                        <Input
                            v-model="payBack.paid_back_on"
                            type="date"
                            class="w-48"
                            min="2000-01-01"
                            :max="today"
                            :aria-label="$t('expenses:approvals.paid_back_on')"
                            data-test="paid-back-on"
                        />
                        <InputError
                            :message="payErrors.paid_back_on ?? payErrors.ids"
                        />
                    </div>
                    <div class="grid gap-1">
                        <Input
                            v-model="payBack.reference"
                            class="w-72"
                            maxlength="120"
                            dir="auto"
                            :placeholder="$t('expenses:approvals.reference')"
                            :aria-label="$t('expenses:approvals.reference')"
                            data-test="paid-reference-input"
                        />
                        <InputError :message="payErrors.reference" />
                    </div>
                    <Button
                        :disabled="!canMark || payBack.processing"
                        data-test="mark-paid"
                        @click="markPaid"
                        >{{ $t('expenses:approvals.paid_back') }}</Button
                    >
                </div>
            </template>
        </section>
    </div>
</template>
