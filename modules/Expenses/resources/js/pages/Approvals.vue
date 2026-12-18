<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { Head, Link, useForm } from '@inertiajs/vue3';
import { ClipboardCheck } from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import ExpenseController from '@/actions/Modules/Expenses/Http/ExpenseController';
import EmptyState from '@/components/EmptyState.vue';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { t } from '@/i18n/strings';
import ExpenseTable from '../components/ExpenseTable.vue';
import ExpenseTabs from '../components/ExpenseTabs.vue';
import MonthNav from '../components/MonthNav.vue';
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
            props.decided.some((r) => r.id === id && r.invoice === null),
        );
    },
);
const giveBack = useForm({
    ids: [] as string[],
    decision: 'reject',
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

        <section class="space-y-4">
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
                                query: { month: m },
                            })
                    "
                />
            </div>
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
                    :choosable="(r) => invoiceOf(r) === null"
                    last="invoice"
                >
                    <template v-if="invoiceOf(row)">
                        <Link
                            v-if="invoiceOf(row)?.href"
                            class="text-primary underline-offset-4 hover:underline"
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
                            :message="backErrors.reason ?? backErrors.ids"
                        />
                    </div>
                    <Button
                        variant="secondary"
                        :disabled="back.length === 0 || giveBack.processing"
                        data-test="give-back"
                        @click="returnApproved"
                        >{{ $t('expenses:approvals.give_back') }}</Button
                    >
                </div>
            </template>
        </section>
    </div>
</template>
